<?php
/**
 * Exposes the WordPress REST API as three abilities — read, write, delete —
 * so MCP clients can dispatch any internal REST API request without needing
 * individual abilities per endpoint, while still being able to gate each kind
 * of request separately.
 *
 * @package HM\RestAbility
 */

namespace HM\RestApiAbilities;

use stdClass;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

use function HM\ContentEdits\apply_to_input as apply_content_edits;
use function HM\ContentEdits\content_raw;
use function HM\RouteRisk\checked_capabilities;
use function HM\RouteRisk\classify_route;
use function HM\RouteRisk\guidance_for_risk;
use function HM\RouteSuggestions\no_route_message;
use function HM\RouteSuggestions\suggest_routes;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Default maximum size, in bytes, of the JSON-encoded response data returned
 * for a single call.
 */
const MAX_RESPONSE_BYTES = 50000;

/**
 * Guidance returned with content_sha256, so a client that has just read
 * content learns it can edit part of it without sending all of it back.
 */
const CONTENT_EDITS_GUIDANCE = 'To change part of this content, write to the same route with params _content_sha256 set to content_sha256 and _content_edits set to a list of {old_string, new_string, expected_matches}, in place of content. Each old_string must match exactly expected_matches times, 1 by default.';

add_action( 'wp_abilities_api_categories_init', __NAMESPACE__ . '\\register_category' );
add_action( 'wp_abilities_api_init', __NAMESPACE__ . '\\register_ability' );
add_filter( 'mcp_adapter_default_server_config', __NAMESPACE__ . '\\filter_mcp_server_config' );

/**
 * Registers the "REST API" ability category.
 */
function register_category(): void {
	wp_register_ability_category(
		'rest-api',
		[
			'label'       => 'REST API',
			'description' => 'WordPress REST API',
		]
	);
}

/**
 * Returns the definition of each REST API ability, keyed by ability name.
 *
 * One shared schema shape, permission callback, and execute callback serve
 * all three abilities; only the allowed methods, description, and MCP
 * annotations differ per tool.
 *
 * @return array<string, array{label: string, methods: string[], description: string, annotations: array}>
 */
function tool_definitions(): array {
	$max_bytes = max_response_bytes();

	return [
		'rest-api/read'   => [
			'label'       => 'Read REST API',
			'methods'     => [ 'GET', 'OPTIONS' ],
			'description' => sprintf(
				'Read any WordPress REST API endpoint internally, or inspect a route\'s parameters with OPTIONS. Call GET / for a list of every route and the methods it accepts, or GET /wp/v2 for one namespace, then OPTIONS on one route for its parameters. A route listed with a regex group, such as /wp/v2/posts/(?P<id>[\\d]+), is called with a value in its place: /wp/v2/posts/123. A route that does not exist returns an error naming the closest registered routes. To find the post, page or file at a URL, GET /hm-rest-ability/v1/url-lookup with the URL as the url param. Responses are capped at %d bytes and trimmed when they exceed it, so narrow them with _fields, per_page, or a more specific route.',
				$max_bytes
			),
			'annotations' => [
				'readonly'      => true,
				'destructive'   => false,
				'idempotent'    => true,
				'openWorldHint' => true,
			],
		],
		'rest-api/write'  => [
			'label'       => 'Write REST API',
			'methods'     => [ 'POST', 'PUT', 'PATCH' ],
			'description' => sprintf(
				'Create or update data through any WordPress REST API endpoint internally. Use rest-api/read first to find the route and its parameters — changes take effect on the live site immediately. To change part of a post\'s content, send _content_edits and _content_sha256 in params instead of content. GET the item with context=edit for its content_sha256, then list each change as {old_string, new_string}. Responses are capped at %d bytes and trimmed when they exceed it, so narrow them with _fields. Confirm with the user before calling, and say what will change.',
				$max_bytes
			),
			'annotations' => [
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => false,
				'openWorldHint' => true,
			],
		],
		'rest-api/delete' => [
			'label'       => 'Delete REST API',
			'methods'     => [ 'DELETE' ],
			'description' => sprintf(
				'Delete data through any WordPress REST API endpoint internally. Use rest-api/read first to confirm what a route holds — deletions take effect on the live site immediately and may not be reversible. Responses are capped at %d bytes and trimmed when they exceed it. Confirm with the user before calling, and say what will change.',
				$max_bytes
			),
			'annotations' => [
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => false,
				'openWorldHint' => true,
			],
		],
	];
}

/**
 * Registers the REST API read, write, and delete abilities.
 */
function register_ability(): void {
	foreach ( tool_definitions() as $name => $tool ) {
		wp_register_ability(
			$name,
			[
				'label'               => $tool['label'],
				'description'         => $tool['description'],
				'category'            => 'rest-api',
				'input_schema'        => input_schema( $tool['methods'] ),
				'output_schema'       => output_schema(),
				'permission_callback' => __NAMESPACE__ . '\\check_permission',
				'execute_callback'    => __NAMESPACE__ . '\\execute',
				'meta'                => [
					'mcp'         => [
						'public' => true,
						'type'   => 'tool',
					],
					'annotations' => $tool['annotations'],
				],
			]
		);
	}
}

/**
 * Returns the input schema shared by the REST API tools.
 *
 * @param string[] $methods HTTP methods the tool accepts.
 * @return array
 */
function input_schema( array $methods ): array {
	$schema = [
		'type'       => 'object',
		'properties' => [
			'method' => [
				'type'        => 'string',
				'enum'        => $methods,
				'description' => 'HTTP method',
			],
			'route'  => [
				'type'        => 'string',
				'description' => 'REST API route path, e.g. /wp/v2/posts or /wp/v2/posts/123',
			],
			'params' => [
				'type'                 => 'object',
				'description'          => 'Query params (GET/DELETE) or body params (POST/PUT/PATCH). Pass _fields to limit which fields come back. On a write, pass _content_edits and _content_sha256 in place of content to change part of a post\'s content.',
				'additionalProperties' => true,
			],
		],
		'required'   => [ 'method', 'route' ],
	];

	if ( in_array( 'GET', $methods, true ) ) {
		$schema['properties']['response_cursor'] = [
			'type'        => 'string',
			'description' => 'Continue a truncated GET with its response_cursor and the same route and params. Each chunk is base64-encoded JSON bytes; concatenate decoded chunks before parsing. A changed response returns 409; restart the read.',
		];
	}

	return $schema;
}

/**
 * Returns the output schema shared by the REST API tools.
 *
 * Every property is optional: a response carries `status`, `headers` and
 * `data`, a failed lookup carries `error`, and an unknown route also carries
 * `suggestions`.
 *
 * @return array
 */
function output_schema(): array {
	return [
		'type'                 => 'object',
		'properties'           => [
			'status'      => [
				'type'        => 'integer',
				'description' => 'HTTP status code of the REST API response.',
			],
			'headers'     => [
				'type'        => [ 'object', 'array' ],
				'description' => 'Response headers, keyed by header name. An empty list when there are none.',
			],
			'data'        => [
				'type'        => [ 'object', 'array', 'string', 'number', 'integer', 'boolean', 'null' ],
				'description' => 'Response body, as JSON. Its shape depends on the route.',
			],
			'response'    => [
				'type'        => 'object',
				'description' => 'GET continuation metadata: base64-json encoding, byte offset, total_bytes, sha256 of the complete JSON, and next_cursor (null at the end).',
			],
			'truncated'   => [
				'type'        => 'object',
				'description' => 'Present when the response was trimmed to fit the size cap. batch_receipt is true when data contains all native batch item statuses and omits their bodies and headers.',
			],
			'error'       => [
				'type'        => 'string',
				'description' => 'What went wrong, when the call could not be made.',
			],
			'suggestions' => [
				'type'        => 'array',
				'description' => 'Closest registered routes, when the route does not exist.',
			],
			'content_sha256' => [
				'type'        => 'string',
				'description' => 'SHA-256 of content.raw, when the response has it. Pass it as _content_sha256 with _content_edits.',
			],
			'guidance'    => [
				'type'        => 'string',
				'description' => 'Advice on calling a route that changes site settings or access, or that deletes data, returned by OPTIONS. Also returned with content_sha256, to explain partial content edits.',
			],
		],
		'additionalProperties' => true,
	];
}

/**
 * Checks whether the current user can perform the requested REST API call.
 *
 * Runs the matched endpoint's own permission_callback first, then gives site
 * policy a chance to narrow that further.
 *
 * @param array $input Ability input, keyed by `method`, `route`, `params`.
 * @return bool|WP_Error
 */
function check_permission( array $input ): bool|WP_Error {
	if ( ! is_user_logged_in() ) {
		return new WP_Error( 'rest_not_logged_in', 'Authentication required.' );
	}

	$input = apply_content_edits( $input );

	if ( is_wp_error( $input ) ) {
		return $input;
	}

	$route  = $input['route'] ?? '';
	$method = strtoupper( $input['method'] ?? 'GET' );
	$params = $input['params'] ?? [];

	$allowed = endpoint_permission( $method, $route, $params );

	if ( true !== $allowed ) {
		return $allowed;
	}

	return apply_policy( $method, $route, $params );
}

/**
 * Checks whether the matched endpoint's own permission_callback allows the
 * requested REST API call.
 *
 * @param string $method HTTP method.
 * @param string $route  REST route path.
 * @param array  $params Query or body params.
 * @param array  $caps   Set to the capabilities the route's permission
 *                       callback asked for.
 * @return bool|WP_Error
 */
function endpoint_permission( string $method, string $route, array $params, array &$caps = [] ): bool|WP_Error {
	$server    = rest_get_server();
	$request   = build_request( $method, $route, $params );
	$endpoints = $server->get_routes();
	$accepted  = [];

	foreach ( $endpoints as $pattern => $handlers ) {
		if ( ! preg_match( '#^' . $pattern . '[/]*$#i', $route, $matches ) ) {
			continue;
		}

		// OPTIONS only reads route metadata via describe_route(); no handler
		// registers it as a method, so matching the route is enough.
		if ( 'OPTIONS' === $method ) {
			return true;
		}

		$url_params = array_filter( $matches, 'is_string', ARRAY_FILTER_USE_KEY );
		$request->set_url_params( $url_params );
		foreach ( $handlers as $handler ) {
			if ( empty( $handler['methods'][ $method ] ) ) {
				$accepted = array_merge( $accepted, array_keys( $handler['methods'] ?? [] ) );
				continue;
			}

			// Prepare the request the way WP_REST_Server::dispatch() does
			// before it runs the permission callback.
			$request->set_attributes( $handler );
			$defaults = [];
			foreach ( $handler['args'] ?? [] as $arg => $options ) {
				if ( isset( $options['default'] ) ) {
					$defaults[ $arg ] = $options['default'];
				}
			}
			$request->set_default_params( $defaults );
			$valid = $request->has_valid_params();
			if ( is_wp_error( $valid ) ) {
				return with_param_reasons( $valid );
			}
			$sanitized = $request->sanitize_params();
			if ( is_wp_error( $sanitized ) ) {
				return with_param_reasons( $sanitized );
			}

			$permission_callback = $handler['permission_callback'] ?? null;
			if ( ! $permission_callback || $permission_callback === '__return_true' ) {
				return true;
			}
			$result = null;
			$caps   = checked_capabilities(
				static function () use ( &$result, $permission_callback, $request ) {
					$result = call_user_func( $permission_callback, $request );
				}
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			return false !== $result && null !== $result;
		}
	}

	// The route exists but none of its handlers take this method.
	if ( $accepted ) {
		return new WP_Error(
			'rest_no_method',
			sprintf( 'Route %s does not accept %s. It accepts %s.', $route, $method, implode( ', ', array_unique( $accepted ) ) ),
			[ 'status' => 405 ]
		);
	}

	// No matching route found, so there's no permission_callback to defer to.
	$suggestions = suggest_routes( $route, array_keys( $endpoints ) );

	return new WP_Error(
		'rest_no_route',
		no_route_message( $route, $suggestions ),
		[
			'status'      => 404,
			'suggestions' => $suggestions,
		]
	);
}

/**
 * Adds the reason for each invalid param to a validation error's message.
 *
 * Core keeps those reasons in the error data, which MCP clients don't see. A
 * reason that doesn't name its param, such as "Invalid parameter.", gets the
 * param name in front.
 *
 * @param WP_Error $error Error from has_valid_params() or sanitize_params().
 * @return WP_Error
 */
function with_param_reasons( WP_Error $error ): WP_Error {
	$data    = $error->get_error_data();
	$reasons = [];

	foreach ( $data['params'] ?? [] as $param => $reason ) {
		if ( ! is_string( $param ) || ! is_string( $reason ) ) {
			continue;
		}

		$names_param = preg_match( '/\b' . preg_quote( $param, '/' ) . '\b/', $reason );
		$reasons[]   = $names_param ? $reason : $param . ': ' . $reason;
	}

	if ( ! $reasons ) {
		return $error;
	}

	return new WP_Error(
		$error->get_error_code(),
		$error->get_error_message() . '. ' . implode( ' ', $reasons ),
		$data
	);
}

/**
 * Gives site policy a chance to deny a REST API call the matched endpoint's
 * own permission_callback has already allowed.
 *
 * @param string $method HTTP method.
 * @param string $route  REST route path.
 * @param array  $params Query or body params.
 * @return bool|WP_Error
 */
function apply_policy( string $method, string $route, array $params ): bool|WP_Error {
	/**
	 * Filters whether a REST API call is allowed by site policy.
	 *
	 * Runs only once the matched endpoint's own permission_callback has
	 * already allowed the call, so a hooked callback can narrow access but
	 * never grant access a user's capabilities would not otherwise allow.
	 * Nothing is denied by default.
	 *
	 * @param string $decision 'allow' (default) or 'deny'.
	 * @param string $method   HTTP method.
	 * @param string $route    REST route path.
	 * @param array  $params   Query or body params.
	 */
	$decision = apply_filters( 'hm_rest_ability_policy', 'allow', $method, $route, $params );

	if ( 'deny' === $decision ) {
		return new WP_Error( 'rest_ability_policy_denied', 'This action is blocked by site policy.' );
	}

	return true;
}

/**
 * Executes the requested REST API call and returns its response.
 *
 * @param array $input Ability input, keyed by `method`, `route`, `params`.
 * @return array
 */
function execute( array $input ): array {
	$input = apply_content_edits( $input );

	if ( is_wp_error( $input ) ) {
		$error_data = $input->get_error_data();

		return response_error( $input->get_error_code(), $input->get_error_message(), (int) ( $error_data['status'] ?? 400 ) );
	}

	$method = strtoupper( $input['method'] ?? 'GET' );
	$route  = $input['route'] ?? '';
	$params = $input['params'] ?? [];

	if ( isset( $input['response_cursor'] ) && 'GET' !== $method ) {
		return response_error( 'rest_invalid_cursor', 'Only GET responses can be continued.', 400 );
	}

	if ( 'OPTIONS' === $method ) {
		return describe_route( $route );
	}

	$request  = build_request( $method, $route, $params );
	$response = rest_do_request( $request );

	if ( is_wp_error( $response ) ) {
		return [ 'error' => $response->get_error_message() ];
	}

	// rest_do_request() dispatches without the `rest_post_dispatch` filter
	// that normally applies `_fields`, so apply it here.
	if ( isset( $params['_fields'] ) ) {
		$response = rest_filter_response_fields( $response, rest_get_server(), $request );
	}

	$embed = isset( $params['_embed'] ) ? rest_parse_embed_param( $params['_embed'] ) : false;
	$data  = rest_get_server()->response_to_data( $response, $embed );

	// Core's output validation accepts only arrays and stdClass objects.
	if ( is_object( $data ) && ! $data instanceof stdClass ) {
		$data = json_decode( wp_json_encode( $data ), true );
	}

	// Continuations re-dispatch GET under the current user's permissions. Pin
	// the entire response and request identity so fragments cannot mix versions,
	// sites, users, or filters. Writes are never re-dispatched for continuation.
	if ( isset( $input['response_cursor'] ) ) {
		return continue_response( $input, $response, $data );
	}

	$full_data = $data;
	$data      = condense_routes( $data );
	$capped    = is_route_index( $data ) ? cap_route_index( $data ) : cap_response_data( $data );

	if ( isset( $capped['truncated'] ) && 'POST' === $method && '/batch/v1' === rtrim( $route, '/' ) && 207 === $response->get_status() ) {
		$capped = cap_batch_response( $data, $capped );
	}

	$result = [
		'status'  => $response->get_status(),
		'headers' => $response->get_headers(),
		'data'    => $capped['data'],
	];

	// Lets a client pass _content_sha256 with its next edit, even when the
	// content itself was trimmed from the response.
	$content_raw = content_raw( $full_data );

	if ( null !== $content_raw ) {
		$result['content_sha256'] = hash( 'sha256', $content_raw );
		$result['guidance']       = CONTENT_EDITS_GUIDANCE;
	}

	if ( isset( $capped['truncated'] ) ) {
		$result['truncated'] = $capped['truncated'];
		$result['truncated']['sha256'] = hash( 'sha256', wp_json_encode( $full_data ) );
		if ( 'GET' === $method ) {
			$result['truncated']['response_cursor'] = response_cursor( 0, response_digest( $input, $response, $full_data ) );
		}
	}

	return $result;
}

/**
 * Preserves the ordered native outcomes of an oversized core REST batch.
 *
 * A 207 alone says nothing about individual writes, and retrying could apply
 * them again. Keep one status per item (or null when validation skipped it).
 *
 * @param mixed $data Native response body.
 * @param array $capped Response already trimmed by the ordinary size cap.
 * @return array
 */
function cap_batch_response( $data, array $capped ): array {
	if ( ! is_array( $data ) || ! is_array( $data['responses'] ?? null ) || ! array_is_list( $data['responses'] ) ) {
		return $capped;
	}

	$validation_failed = 'validation' === ( $data['failed'] ?? null );
	$receipt           = $validation_failed ? [ 'failed' => 'validation' ] : [];
	$receipt['responses'] = [];

	foreach ( $data['responses'] as $response ) {
		if ( null === $response && $validation_failed ) {
			$receipt['responses'][] = null;
			continue;
		}

		$status = $response['status'] ?? null;
		if ( ! is_int( $status ) || $status < 200 || $status > 599 ) {
			return $capped;
		}
		$receipt['responses'][] = [ 'status' => $status ];
	}

	if ( encoded_size( $receipt ) > $capped['truncated']['max_bytes'] ) {
		return $capped;
	}

	$capped['data'] = $receipt;
	unset( $capped['truncated']['omitted_fields'] );
	$capped['truncated']['batch_receipt'] = true;
	$capped['truncated']['hint'] = 'Every batch item status is retained. Item bodies and headers were omitted. Read affected resources to inspect current state before retrying.';

	return $capped;
}

/**
 * Returns a native-shaped error without dispatching another operation.
 *
 * @param string $code Error code.
 * @param string $message Repair guidance.
 * @param int $status HTTP status.
 */
function response_error( string $code, string $message, int $status ): array {
	$capped = cap_response_data( compact( 'code', 'message' ) );
	return [
		'status'  => $status,
		'headers' => [],
	] + $capped;
}

/**
 * Identifies one complete response under its current request authority.
 *
 * @param array $input Ability input.
 * @param WP_REST_Response $response Native response.
 * @param mixed $data Complete response data.
 */
function response_digest( array $input, WP_REST_Response $response, $data ): string {
	return hash( 'sha256', wp_json_encode( [
		get_current_blog_id(),
		get_current_user_id(),
		$input['method'],
		$input['route'],
		$input['params'] ?? [],
		$response->get_status(),
		$response->get_headers(),
		$data,
	] ) );
}

/**
 * Encodes a byte position and response identity, never an authorization grant.
 *
 * @param int $offset Byte offset.
 * @param string $digest Response identity.
 */
function response_cursor( int $offset, string $digest ): string {
	return base64_encode( wp_json_encode( [ $offset, $digest ] ) );
}

/**
 * Returns a bounded fragment of a re-read, unchanged GET response.
 *
 * Base64 lets chunks split at any byte, including inside UTF-8 characters.
 * The data cap applies to the encoded fragment, as it does to ordinary data.
 *
 * @param array $input Ability input.
 * @param WP_REST_Response $response Re-dispatched response.
 * @param mixed $data Complete response data.
 */
function continue_response( array $input, WP_REST_Response $response, $data ): array {
	$cursor = json_decode( base64_decode( $input['response_cursor'], true ) ?: '', true );
	if ( ! is_array( $cursor ) || count( $cursor ) !== 2 || ! is_int( $cursor[0] ) || $cursor[0] < 0 || ! is_string( $cursor[1] ) ) {
		return response_error( 'rest_invalid_cursor', 'Use the response_cursor returned by the initial GET.', 400 );
	}

	$digest = response_digest( $input, $response, $data );
	if ( ! hash_equals( $digest, $cursor[1] ) ) {
		return response_error( 'rest_response_changed', 'The response changed. Restart the GET before continuing.', 409 );
	}

	$json      = wp_json_encode( $data );
	$total     = strlen( $json );
	$max_bytes = max_response_bytes();
	// Four base64 bytes encode three source bytes. Reserve JSON's two quotes.
	$size = $max_bytes > 0 ? intdiv( max( 0, $max_bytes - 2 ), 4 ) * 3 : $total;
	if ( $size < 1 || $cursor[0] >= $total ) {
		return response_error( 'rest_invalid_cursor', 'The response cursor or configured response cap cannot produce a chunk.', 400 );
	}

	$chunk = substr( $json, $cursor[0], $size );
	$next  = $cursor[0] + strlen( $chunk );
	return [
		'status'   => $response->get_status(),
		'headers'  => $response->get_headers(),
		'data'     => base64_encode( $chunk ),
		'response' => [
			'encoding'    => 'base64-json',
			'offset'      => $cursor[0],
			'total_bytes' => $total,
			'sha256'      => hash( 'sha256', $json ),
			'next_cursor' => $next < $total ? response_cursor( $next, $digest ) : null,
		],
	];
}

/**
 * Returns one route's supported methods and parameters.
 *
 * Core answers OPTIONS in WP_REST_Server::serve_request(), which
 * rest_do_request() never reaches, so this builds the same description from
 * the route table directly.
 *
 * @param string $route REST route path.
 * @return array
 */
function describe_route( string $route ): array {
	$server = rest_get_server();

	foreach ( $server->get_routes() as $pattern => $handlers ) {
		if ( ! preg_match( '#^' . $pattern . '[/]*$#i', $route ) ) {
			continue;
		}

		$capped = cap_response_data( $server->get_data_for_route( $pattern, $handlers, 'help' ) );
		$result = [
			'status' => 200,
			'data'   => $capped['data'],
		];

		if ( isset( $capped['truncated'] ) ) {
			$result['truncated'] = $capped['truncated'];
		}

		$guidance = route_guidance( $route, $handlers );
		if ( '' !== $guidance ) {
			$result['guidance'] = $guidance;
		}

		return $result;
	}

	$suggestions = suggest_routes( $route, array_keys( $server->get_routes() ) );

	return [
		'status'      => 404,
		'error'       => no_route_message( $route, $suggestions ),
		'suggestions' => $suggestions,
	];
}

/**
 * Returns guidance for a route, based on the riskiest method it supports.
 *
 * A route can register several methods under one pattern — for example GET
 * and DELETE on the same post — so this checks every non-read method the
 * route handles and uses the highest risk tier found. GET and HEAD are never
 * risky and are skipped.
 *
 * @param string $route    REST route path.
 * @param array  $handlers Route handlers, as returned by
 *                          WP_REST_Server::get_routes().
 * @return string Guidance sentence, or an empty string for a routine route
 *                with nothing else registered.
 */
function route_guidance( string $route, array $handlers ): string {
	$risk = 'routine';

	foreach ( $handlers as $handler ) {
		foreach ( array_keys( $handler['methods'] ?? [] ) as $method ) {
			if ( in_array( $method, [ 'GET', 'HEAD' ], true ) ) {
				continue;
			}

			$method_risk = classify_route( $route, $method );

			if ( 'irreversible' === $method_risk ) {
				$risk = 'irreversible';
				break 2;
			}

			if ( 'site-config' === $method_risk ) {
				$risk = 'site-config';
			}
		}
	}

	$guidance = guidance_for_risk( $risk );

	/**
	 * Filters the guidance text for a route.
	 *
	 * Fires after the built-in risk-tier guidance is assembled, so a
	 * callback can add to it, replace it, or supply guidance for something
	 * the risk tiers don't cover. This plugin registers one such callback
	 * itself, in inc/status-field-guidance.php, as a working example: it
	 * flags a route with a publishable `status` field.
	 *
	 * @param string $guidance Guidance text so far, or '' for a routine
	 *                          route with nothing else registered.
	 * @param string $route    REST route path.
	 * @param array  $handlers Route handlers, as returned by
	 *                          WP_REST_Server::get_routes().
	 */
	return apply_filters( 'hm_rest_ability_route_guidance', $guidance, $route, $handlers );
}

/**
 * Reduces an index response's routes to a path => methods map.
 *
 * The full index carries every parameter of every route, which is around a
 * megabyte on a stock site. Trimming that by size drops the route list
 * altogether, which is the one part a client actually needs. Keeping the paths
 * and methods costs a few kilobytes, and OPTIONS fills in the detail for
 * whichever route the client picks.
 *
 * @param mixed $data Response data.
 * @return mixed
 */
function condense_routes( $data ) {
	if ( ! is_array( $data ) || empty( $data['routes'] ) || ! is_array( $data['routes'] ) ) {
		return $data;
	}

	$condensed = [];

	foreach ( $data['routes'] as $path => $descriptor ) {
		$condensed[ $path ] = $descriptor['methods'] ?? [];
	}

	$data['routes'] = $condensed;

	return $data;
}

/**
 * Checks whether response data is the REST API index, `GET /`.
 *
 * @param mixed $data Response data.
 * @return bool
 */
function is_route_index( $data ): bool {
	return is_array( $data )
		&& is_array( $data['routes'] ?? null )
		&& is_array( $data['namespaces'] ?? null );
}

/**
 * Trims the REST API index down to the maximum response size.
 *
 * The condensed route list is the index's one large field, so the general
 * trimming in cap_response_data() would drop it whole and leave a client
 * nothing to discover routes from. Instead the list is replaced by a count of
 * routes per namespace, and the client is pointed at the namespace indexes,
 * which each fit on their own.
 *
 * @param array $data Condensed index data.
 * @return array Keyed by `data`, plus `truncated` when the list was replaced.
 */
function cap_route_index( array $data ): array {
	$max_bytes = max_response_bytes();

	if ( $max_bytes <= 0 || encoded_size( $data ) <= $max_bytes ) {
		return [ 'data' => $data ];
	}

	$counts = [];

	foreach ( array_keys( $data['routes'] ) as $path ) {
		$route_namespace = route_namespace( (string) $path, $data['namespaces'] );

		if ( null === $route_namespace ) {
			continue;
		}

		$counts[ $route_namespace ] = ( $counts[ $route_namespace ] ?? 0 ) + 1;
	}

	unset( $data['routes'] );
	$data['route_counts'] = $counts;

	$capped              = cap_response_data( $data );
	$capped['truncated'] = [
		'reason'    => 'response_too_large',
		'max_bytes' => $max_bytes,
		'hint'      => 'The route list is too long to return at once, so route_counts gives the number of routes in each namespace instead. Call GET /<namespace>, for example GET /wp/v2, to list the routes in one namespace.',
	] + ( $capped['truncated'] ?? [] );

	return $capped;
}

/**
 * Returns the namespace a route path belongs to.
 *
 * Namespaces can nest, as `jetpack/v4` and `jetpack/v4/stats-app` do, so
 * the longest one the path sits under wins.
 *
 * @param string   $path       Route path.
 * @param string[] $namespaces Registered namespaces, from the index.
 * @return string|null The namespace, or null for a path outside all of them.
 */
function route_namespace( string $path, array $namespaces ): ?string {
	$longest = null;

	foreach ( $namespaces as $route_namespace ) {
		$prefix = '/' . trim( (string) $route_namespace, '/' );

		if ( $path !== $prefix && 0 !== strpos( $path, $prefix . '/' ) ) {
			continue;
		}

		if ( null === $longest || strlen( $prefix ) > strlen( $longest ) ) {
			$longest = $prefix;
		}
	}

	return null === $longest ? null : ltrim( $longest, '/' );
}

/**
 * Returns the maximum size, in bytes, of the response data for one call.
 *
 * @return int
 */
function max_response_bytes(): int {
	/**
	 * Filters the maximum size, in bytes, of the response data returned for a
	 * single read, write, or delete call. Zero or less disables trimming.
	 *
	 * @param int $max_bytes Maximum response size in bytes.
	 */
	return (int) apply_filters( 'hm_rest_ability_max_response_bytes', MAX_RESPONSE_BYTES );
}

/**
 * Trims response data down to the maximum response size.
 *
 * Lists keep as many leading items as fit. Objects keep their smallest fields
 * and name the ones left out. Strings are cut short. Anything within the limit
 * is returned untouched.
 *
 * @param mixed $data Response data.
 * @return array Keyed by `data`, plus `truncated` when something was removed.
 */
function cap_response_data( $data ): array {
	$max_bytes = max_response_bytes();

	if ( $max_bytes <= 0 || encoded_size( $data ) <= $max_bytes ) {
		return [ 'data' => $data ];
	}

	$truncated = [
		'reason'    => 'response_too_large',
		'max_bytes' => $max_bytes,
		'hint'      => 'Narrow the response with _fields, per_page, or a more specific route.',
	];

	if ( is_string( $data ) ) {
		return [
			'data'      => substr( $data, 0, $max_bytes ),
			'truncated' => $truncated,
		];
	}

	if ( ! is_array( $data ) ) {
		return [ 'data' => $data ];
	}

	if ( wp_is_numeric_array( $data ) ) {
		$kept = [];
		$size = 2;

		foreach ( $data as $item ) {
			$item_size = encoded_size( $item ) + 1;
			if ( $size + $item_size > $max_bytes ) {
				break;
			}
			$kept[] = $item;
			$size  += $item_size;
		}

		$truncated['returned'] = count( $kept );
		$truncated['total']    = count( $data );
		$truncated['hint']     = $kept
			? sprintf(
				'If the route supports pagination, request per_page of %d or fewer and step through the list with page. Otherwise, or as well, narrow each item with _fields.',
				count( $kept )
			)
			: 'A single item is larger than the limit. Narrow each item with _fields.';

		return [
			'data'      => $kept,
			'truncated' => $truncated,
		];
	}

	$field_sizes = [];
	foreach ( $data as $key => $value ) {
		$field_sizes[ $key ] = encoded_size( $value ) + strlen( (string) $key ) + 4;
	}
	asort( $field_sizes );

	$kept    = [];
	$omitted = [];
	$size    = 2;

	foreach ( $field_sizes as $key => $field_size ) {
		if ( $size + $field_size <= $max_bytes ) {
			$kept[ $key ] = true;
			$size        += $field_size;
			continue;
		}
		$omitted[ $key ] = $field_size;
	}

	$truncated['omitted_fields'] = $omitted;

	return [
		// array_intersect_key() against the original keeps the field order.
		'data'      => array_intersect_key( $data, $kept ),
		'truncated' => $truncated,
	];
}

/**
 * Returns the size, in bytes, of a value once JSON-encoded.
 *
 * @param mixed $value Value to measure.
 * @return int
 */
function encoded_size( $value ): int {
	$encoded = wp_json_encode( $value );

	return false === $encoded ? 0 : strlen( $encoded );
}

/**
 * Filters the default MCP Adapter server config to namespace it by site, and
 * to expose these abilities as tools in their own right.
 *
 * Without this the abilities are only reachable through the adapter's generic
 * `execute-ability` tool, which hides their input schemas behind a generic one.
 *
 * @param array $config Default server config.
 * @return array
 */
function filter_mcp_server_config( array $config ): array {
	$site_name              = sanitize_title( get_bloginfo( 'name' ) );
	$config['server_id']    = 'mcp-' . $site_name;
	$config['server_name']  = get_bloginfo( 'name' ) . ' MCP Server';
	$config['server_route'] = 'mcp-' . $site_name;

	$tools           = array_merge( $config['tools'] ?? [], array_keys( tool_definitions() ) );
	$config['tools'] = array_values( array_unique( $tools ) );

	return $config;
}

/**
 * Builds a WP_REST_Request for the given method, route and params.
 *
 * @param string $method HTTP method.
 * @param string $route  REST route path.
 * @param array  $params Query or body params.
 * @return WP_REST_Request
 */
function build_request( string $method, string $route, array $params ): WP_REST_Request {
	$request = new WP_REST_Request( $method, $route );

	if ( in_array( $method, [ 'GET', 'HEAD', 'DELETE' ], true ) ) {
		$request->set_query_params( $params );
	} else {
		$request->set_body_params( $params );
	}

	return $request;
}

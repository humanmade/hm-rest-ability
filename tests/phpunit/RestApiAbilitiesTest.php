<?php
/**
 * Unit tests for inc/rest-api-abilities.php.
 */

namespace HM\RestAbility\Tests;

use Brain\Monkey\Functions;
use WP\MCP\Domain\Utils\SchemaTransformer;
use WP_Error;
use WP_REST_Response;
use WP_REST_Server;

use function HM\RestApiAbilities\build_request;
use function HM\RestApiAbilities\response_digest;
use function HM\RestApiAbilities\response_cursor;
use function HM\RestApiAbilities\continue_response;
use function HM\RestApiAbilities\cap_route_index;
use function HM\RestApiAbilities\route_namespace;
use function HM\RestApiAbilities\cap_response_data;
use function HM\RestApiAbilities\condense_routes;
use function HM\RestApiAbilities\check_permission;
use function HM\RestApiAbilities\execute;
use function HM\RestApiAbilities\filter_mcp_server_config;
use function HM\RestApiAbilities\max_response_bytes;
use function HM\RestApiAbilities\output_schema;
use function HM\RestApiAbilities\register_ability;

class RestApiAbilitiesTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		$this->load_plugin_file( 'inc/route-risk.php' );
		$this->load_plugin_file( 'inc/route-suggestions.php' );
		$this->load_plugin_file( 'inc/content-edits.php' );
		$this->load_plugin_file( 'inc/rest-api-abilities.php' );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
	}

	/**
	 * Calls register_ability() with wp_register_ability stubbed to capture
	 * each ability's registration args, keyed by ability name.
	 *
	 * @return array<string, array>
	 */
	private function register_and_capture(): array {
		$registered = [];
		Functions\when( 'wp_register_ability' )->alias(
			static function ( string $name, array $args ) use ( &$registered ) {
				$registered[ $name ] = $args;
			}
		);

		register_ability();

		return $registered;
	}

	public function test_register_ability_registers_read_write_and_delete_tools(): void {
		$registered = $this->register_and_capture();

		$this->assertSame(
			[ 'rest-api/read', 'rest-api/write', 'rest-api/delete' ],
			array_keys( $registered )
		);
	}

	public function test_register_ability_narrows_the_method_enum_per_tool(): void {
		$registered = $this->register_and_capture();

		$this->assertSame(
			[ 'GET', 'OPTIONS' ],
			$registered['rest-api/read']['input_schema']['properties']['method']['enum']
		);
		$this->assertSame(
			[ 'POST', 'PUT', 'PATCH' ],
			$registered['rest-api/write']['input_schema']['properties']['method']['enum']
		);
		$this->assertSame(
			[ 'DELETE' ],
			$registered['rest-api/delete']['input_schema']['properties']['method']['enum']
		);
	}

	public function test_register_ability_sets_annotations_per_tool(): void {
		$registered = $this->register_and_capture();

		$this->assertSame(
			[
				'readonly'      => true,
				'destructive'   => false,
				'idempotent'    => true,
				'openWorldHint' => true,
			],
			$registered['rest-api/read']['meta']['annotations']
		);
		$this->assertSame(
			[
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => false,
				'openWorldHint' => true,
			],
			$registered['rest-api/write']['meta']['annotations']
		);
		$this->assertSame(
			[
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => false,
				'openWorldHint' => true,
			],
			$registered['rest-api/delete']['meta']['annotations']
		);
	}

	public function test_register_ability_asks_write_and_delete_tools_to_confirm_with_the_user(): void {
		$registered = $this->register_and_capture();

		$this->assertStringContainsString( 'Confirm with the user before calling', $registered['rest-api/write']['description'] );
		$this->assertStringContainsString( 'Confirm with the user before calling', $registered['rest-api/delete']['description'] );
		$this->assertStringNotContainsString( 'Confirm with the user before calling', $registered['rest-api/read']['description'] );
	}

	public function test_the_write_tool_tells_clients_about_partial_content_edits(): void {
		$registered = $this->register_and_capture();

		$this->assertStringContainsString( '_content_edits', $registered['rest-api/write']['description'] );
		$this->assertStringContainsString( '_content_sha256', $registered['rest-api/write']['description'] );
		$this->assertStringContainsString( '_content_edits', $registered['rest-api/write']['input_schema']['properties']['params']['description'] );
		$this->assertStringNotContainsString( '_content_edits', $registered['rest-api/delete']['description'] );
	}

	public function test_register_ability_shares_one_output_schema_across_the_tools(): void {
		foreach ( $this->register_and_capture() as $args ) {
			$this->assertSame( output_schema(), $args['output_schema'] );
		}
	}

	public function test_output_schema_is_an_object_with_every_property_optional_and_described(): void {
		$schema = output_schema();

		$this->assertSame( 'object', $schema['type'] );
		$this->assertArrayNotHasKey( 'required', $schema );
		$this->assertTrue( $schema['additionalProperties'] );
		$this->assertSame(
			[ 'status', 'headers', 'data', 'response', 'truncated', 'error', 'suggestions', 'content_sha256', 'guidance' ],
			array_keys( $schema['properties'] )
		);

		foreach ( $schema['properties'] as $property ) {
			$this->assertNotSame( '', $property['description'] );
		}
	}

	public function test_output_schema_is_not_wrapped_by_the_adapter(): void {
		$transformed = SchemaTransformer::transform_to_object_schema( output_schema(), 'result' );

		$this->assertFalse( $transformed['was_transformed'] );
		$this->assertSame( output_schema(), $transformed['schema'] );
	}

	public function test_register_ability_shares_permission_and_execute_callbacks(): void {
		$registered = $this->register_and_capture();

		foreach ( $registered as $args ) {
			$this->assertSame( 'HM\\RestApiAbilities\\check_permission', $args['permission_callback'] );
			$this->assertSame( 'HM\\RestApiAbilities\\execute', $args['execute_callback'] );
		}
	}

	public function test_check_permission_requires_login(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );

		$result = check_permission( [ 'method' => 'GET', 'route' => '/wp/v2/posts' ] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_not_logged_in', $result->get_error_code() );
	}

	public function test_check_permission_denies_unmatched_routes(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias( static fn ( $tag, $value ) => $value );

		$server = new WP_REST_Server();
		$server->set_routes( [] );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = check_permission( [ 'method' => 'GET', 'route' => '/does/not/exist' ] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_no_route', $result->get_error_code() );
	}

	public function test_check_permission_allows_options_on_a_matched_route(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );

		$server = new WP_REST_Server();
		$server->set_routes( [
			'/wp/v2/posts' => [
				[
					// OPTIONS is never a registered method here — core handles
					// it separately from dispatch — so only GET is listed.
					'methods'             => [ 'GET' => true ],
					'permission_callback' => static fn () => false,
				],
			],
		] );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = check_permission( [ 'method' => 'OPTIONS', 'route' => '/wp/v2/posts' ] );

		$this->assertTrue( $result );
	}

	public function test_check_permission_denies_options_on_an_unmatched_route(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );

		$server = new WP_REST_Server();
		$server->set_routes( [] );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = check_permission( [ 'method' => 'OPTIONS', 'route' => '/does/not/exist' ] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_no_route', $result->get_error_code() );
	}

	public function test_check_permission_names_close_matches_for_an_unknown_route(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias( static fn ( $tag, $value ) => $value );

		$server = new WP_REST_Server();
		$server->set_routes( [
			'/wp/v2'                                  => [ [ 'methods' => [ 'GET' => true ] ] ],
			'/wp/v2/posts'                            => [ [ 'methods' => [ 'GET' => true ] ] ],
			'/wp/v2/block-patterns/patterns'          => [ [ 'methods' => [ 'GET' => true ] ] ],
			'/wp/v2/block-patterns/categories'        => [ [ 'methods' => [ 'GET' => true ] ] ],
			'/wp/v2/global-styles/(?P<id>[\/\d+]+)' => [ [ 'methods' => [ 'GET' => true ] ] ],
		] );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = check_permission( [ 'method' => 'GET', 'route' => '/wp/v2/patterns' ] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_no_route', $result->get_error_code() );
		$this->assertSame(
			[ '/wp/v2/block-patterns/patterns', '/wp/v2/block-patterns/categories' ],
			$result->get_error_data()['suggestions']
		);
		$this->assertStringContainsString( 'Did you mean: /wp/v2/block-patterns/patterns, /wp/v2/block-patterns/categories?', $result->get_error_message() );
		$this->assertStringContainsString( 'GET /wp/v2', $result->get_error_message() );

		$result = check_permission( [ 'method' => 'GET', 'route' => '/wp/v2/global-styles' ] );

		$this->assertSame( [ '/wp/v2/global-styles/{id}' ], $result->get_error_data()['suggestions'] );
		$this->assertStringContainsString( 'Replace each {name} placeholder', $result->get_error_message() );
	}

	public function test_check_permission_reports_a_method_the_route_does_not_accept(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias( static fn ( $tag, $value ) => $value );

		$server = new WP_REST_Server();
		$server->set_routes( [
			'/wp/v2/block-patterns/patterns' => [
				[
					'methods'             => [ 'GET' => true ],
					'permission_callback' => '__return_true',
				],
			],
		] );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = check_permission( [ 'method' => 'POST', 'route' => '/wp/v2/block-patterns/patterns' ] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_no_method', $result->get_error_code() );
		$this->assertSame( 'Route /wp/v2/block-patterns/patterns does not accept POST. It accepts GET.', $result->get_error_message() );
		$this->assertSame( 405, $result->get_error_data()['status'] );
	}

	public function test_check_permission_finds_the_method_on_a_later_matching_route(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias( static fn ( $tag, $value ) => $value );

		$server = new WP_REST_Server();
		$server->set_routes( [
			'/wp/v2/things' => [
				[
					'methods'             => [ 'GET' => true ],
					'permission_callback' => '__return_true',
				],
			],
			'/wp/v2/(?P<any>[a-z]+)' => [
				[
					'methods'             => [ 'POST' => true ],
					'permission_callback' => '__return_true',
				],
			],
		] );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$this->assertTrue( check_permission( [ 'method' => 'POST', 'route' => '/wp/v2/things' ] ) );
	}

	public function test_check_permission_runs_the_route_permission_callback(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );

		$server = new WP_REST_Server();
		$server->set_routes( [
			'/wp/v2/posts' => [
				[
					'methods'             => [ 'GET' => true ],
					'permission_callback' => static fn () => false,
				],
			],
		] );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = check_permission( [ 'method' => 'GET', 'route' => '/wp/v2/posts' ] );

		$this->assertFalse( $result );
	}

	public function test_check_permission_denies_when_the_permission_callback_returns_null(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias( static fn ( $tag, $value ) => $value );

		$server = new WP_REST_Server();
		$server->set_routes( [
			'/wp/v2/posts' => [
				[
					'methods'             => [ 'GET' => true ],
					'permission_callback' => static fn () => null,
				],
			],
		] );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = check_permission( [ 'method' => 'GET', 'route' => '/wp/v2/posts' ] );

		$this->assertFalse( $result );
	}

	public function test_check_permission_allows_return_true_shortcut(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias( static fn ( $tag, $value ) => $value );

		$server = new WP_REST_Server();
		$server->set_routes( [
			'/wp/v2/posts' => [
				[
					'methods'             => [ 'GET' => true ],
					'permission_callback' => '__return_true',
				],
			],
		] );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = check_permission( [ 'method' => 'GET', 'route' => '/wp/v2/posts' ] );

		$this->assertTrue( $result );
	}

	/**
	 * Returns a route table shaped like core's single-plugin route, whose
	 * sanitize_callback adds the `.php` suffix the permission check needs.
	 *
	 * @param callable $permission_callback Permission callback for GET.
	 * @return WP_REST_Server
	 */
	private function plugin_route_server( callable $permission_callback ): WP_REST_Server {
		$server = new WP_REST_Server();
		$server->set_routes( [
			'/wp/v2/plugins/(?P<plugin>[^.\/]+(?:\/[^.\/]+)?)' => [
				[
					'methods'             => [ 'GET' => true ],
					'permission_callback' => $permission_callback,
					'args'                => [
						'plugin'  => [
							'sanitize_callback' => static fn ( $plugin ) => $plugin . '.php',
						],
						'context' => [
							'default' => 'view',
						],
					],
				],
			],
		] );

		return $server;
	}

	public function test_check_permission_sanitizes_url_params_before_the_permission_callback(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias( static fn ( $tag, $value ) => $value );

		$seen   = [];
		$server = $this->plugin_route_server(
			static function ( $request ) use ( &$seen ) {
				$seen = [
					'plugin'  => $request->get_param( 'plugin' ),
					'context' => $request->get_param( 'context' ),
				];

				return 'akismet/akismet.php' === $seen['plugin']
					? true
					: new WP_Error( 'rest_plugin_not_found', 'Plugin not found.' );
			}
		);
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = check_permission( [ 'method' => 'GET', 'route' => '/wp/v2/plugins/akismet/akismet' ] );

		$this->assertTrue( $result );
		$this->assertSame( [ 'plugin' => 'akismet/akismet.php', 'context' => 'view' ], $seen );
	}

	public function test_check_permission_returns_invalid_params_without_running_the_permission_callback(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );

		$called = false;
		$server = new WP_REST_Server();
		$server->set_routes( [
			'/wp/v2/posts' => [
				[
					'methods'             => [ 'GET' => true ],
					'permission_callback' => static function () use ( &$called ) {
						$called = true;
						return true;
					},
					'args'                => [
						'per_page' => [
							'validate_callback' => static fn ( $value ) => is_numeric( $value )
								? true
								: new WP_Error( 'rest_invalid_type', 'per_page is not of type integer.' ),
						],
					],
				],
			],
		] );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = check_permission( [
			'method' => 'GET',
			'route'  => '/wp/v2/posts',
			'params' => [ 'per_page' => 'lots' ],
		] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_invalid_param', $result->get_error_code() );
		$this->assertSame( 'Invalid parameter(s): per_page. per_page is not of type integer.', $result->get_error_message() );
		$this->assertSame( [ 'per_page' => 'per_page is not of type integer.' ], $result->get_error_data()['params'] );
		$this->assertFalse( $called );
	}

	public function test_check_permission_names_the_param_for_a_generic_reason(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );

		$server = new WP_REST_Server();
		$server->set_routes( [
			'/wp/v2/things' => [
				[
					'methods'             => [ 'GET' => true ],
					'permission_callback' => '__return_true',
					'args'                => [
						'id'     => [
							'validate_callback' => static fn () => false,
						],
						'status' => [
							'validate_callback' => static fn () => false,
						],
					],
				],
			],
		] );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = check_permission( [
			'method' => 'GET',
			'route'  => '/wp/v2/things',
			'params' => [ 'id' => 'x', 'status' => 'y' ],
		] );

		$this->assertSame(
			'Invalid parameter(s): id, status. id: Invalid parameter. status: Invalid parameter.',
			$result->get_error_message()
		);
	}

	public function test_check_permission_policy_filter_never_runs_after_a_capability_denial(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );

		$server = new WP_REST_Server();
		$server->set_routes( [
			'/wp/v2/posts' => [
				[
					'methods'             => [ 'GET' => true ],
					'permission_callback' => static fn () => false,
				],
			],
		] );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		// apply_filters is deliberately left unstubbed: if the policy filter
		// ran after a capability denial, Brain Monkey would fail this test
		// for calling an unexpected function.
		$result = check_permission( [ 'method' => 'GET', 'route' => '/wp/v2/posts' ] );

		$this->assertFalse( $result );
	}

	public function test_check_permission_applies_the_policy_filter_with_the_call_details(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );

		$server = new WP_REST_Server();
		$server->set_routes( [
			'/wp/v2/posts' => [
				[
					'methods'             => [ 'GET' => true ],
					'permission_callback' => '__return_true',
				],
			],
		] );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		Functions\expect( 'apply_filters' )
			->once()
			->with( 'hm_rest_ability_policy', 'allow', 'GET', '/wp/v2/posts', [ 'per_page' => 5 ] )
			->andReturn( 'allow' );

		$result = check_permission( [
			'method' => 'GET',
			'route'  => '/wp/v2/posts',
			'params' => [ 'per_page' => 5 ],
		] );

		$this->assertTrue( $result );
	}

	public function test_check_permission_denies_when_the_policy_filter_returns_deny(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );

		$server = new WP_REST_Server();
		$server->set_routes( [
			'/wp/v2/posts' => [
				[
					'methods'             => [ 'DELETE' => true ],
					'permission_callback' => '__return_true',
				],
			],
		] );
		Functions\when( 'rest_get_server' )->justReturn( $server );
		Functions\when( 'apply_filters' )->justReturn( 'deny' );

		$result = check_permission( [ 'method' => 'DELETE', 'route' => '/wp/v2/posts' ] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_ability_policy_denied', $result->get_error_code() );
	}

	public function test_build_request_sets_query_params_for_get(): void {
		$request = build_request( 'GET', '/wp/v2/posts', [ 'per_page' => 5 ] );

		$this->assertSame( [ 'per_page' => 5 ], $request->get_query_params() );
		$this->assertSame( [], $request->get_body_params() );
	}

	public function test_build_request_sets_body_params_for_post(): void {
		$request = build_request( 'POST', '/wp/v2/posts', [ 'title' => 'Hello' ] );

		$this->assertSame( [ 'title' => 'Hello' ], $request->get_body_params() );
		$this->assertSame( [], $request->get_query_params() );
	}

	public function test_execute_returns_error_message_for_wp_errors(): void {
		Functions\when( 'rest_do_request' )->justReturn( new WP_Error( 'rest_no_route', 'No route found.' ) );

		$result = execute( [ 'method' => 'GET', 'route' => '/nope' ] );

		$this->assertSame( [ 'error' => 'No route found.' ], $result );
	}

	public function test_execute_returns_status_headers_and_data(): void {
		$response = new WP_REST_Response( null, 200 );
		$response->header( 'X-Test', 'yes' );

		Functions\when( 'rest_do_request' )->justReturn( $response );

		$server = new WP_REST_Server();
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = execute( [ 'method' => 'GET', 'route' => '/wp/v2/posts' ] );

		$this->assertSame( 200, $result['status'] );
		$this->assertSame( [ 'X-Test' => 'yes' ], $result['headers'] );
		$this->assertSame( [ 'status' => 200 ], $result['data'] );
	}

	/**
	 * Runs execute() against a response whose data is the given value.
	 *
	 * @param mixed $data Value `response_to_data()` returns.
	 * @return array
	 */
	private function execute_with_response_data( $data ): array {
		Functions\when( 'rest_do_request' )->justReturn( new WP_REST_Response( null, 200 ) );

		$server = new WP_REST_Server();
		$server->set_response_data( $data );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		return execute( [ 'method' => 'GET', 'route' => '/wp/v2/posts/1' ] );
	}

	public function test_execute_converts_plain_object_data_to_an_array(): void {
		$plain  = new class() {
			public int $ID         = 7;
			public string $post_title = 'Hello';
		};
		$result = $this->execute_with_response_data( $plain );

		$this->assertSame( [ 'ID' => 7, 'post_title' => 'Hello' ], $result['data'] );
	}

	public function test_execute_leaves_stdclass_data_alone(): void {
		$data   = (object) [ 'ID' => 7 ];
		$result = $this->execute_with_response_data( $data );

		$this->assertSame( $data, $result['data'] );
	}

	public function test_execute_converts_json_serializable_data_to_what_it_serializes_to(): void {
		$data   = new class() implements \JsonSerializable {
			public function jsonSerialize(): string {
				return 'serialized';
			}
		};
		$result = $this->execute_with_response_data( $data );

		$this->assertSame( 'serialized', $result['data'] );
	}

	/**
	 * Overrides the response size cap for one test, leaving every other
	 * filtered value passing straight through.
	 */
	private function set_max_response_bytes( int $bytes ): void {
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, $value ) use ( $bytes ) {
				return 'hm_rest_ability_max_response_bytes' === $hook ? $bytes : $value;
			}
		);
	}

	public function test_max_response_bytes_is_filterable(): void {
		$this->set_max_response_bytes( 123 );

		$this->assertSame( 123, max_response_bytes() );
	}

	public function test_cap_response_data_leaves_small_payloads_alone(): void {
		$data = [ 'id' => 1, 'title' => 'Hello' ];

		$result = cap_response_data( $data );

		$this->assertSame( $data, $result['data'] );
		$this->assertArrayNotHasKey( 'truncated', $result );
	}

	public function test_cap_response_data_is_skipped_when_the_cap_is_zero(): void {
		$this->set_max_response_bytes( 0 );
		$data = [ str_repeat( 'a', 1000 ) ];

		$result = cap_response_data( $data );

		$this->assertSame( $data, $result['data'] );
		$this->assertArrayNotHasKey( 'truncated', $result );
	}

	public function test_cap_response_data_truncates_lists(): void {
		$this->set_max_response_bytes( 100 );
		$data = array_fill( 0, 50, str_repeat( 'z', 20 ) );

		$result = cap_response_data( $data );

		$this->assertLessThan( 50, count( $result['data'] ) );
		$this->assertNotEmpty( $result['data'] );
		$this->assertSame( array_slice( $data, 0, count( $result['data'] ) ), $result['data'] );
		$this->assertSame( 'response_too_large', $result['truncated']['reason'] );
		$this->assertSame( count( $result['data'] ), $result['truncated']['returned'] );
		$this->assertSame( 50, $result['truncated']['total'] );
		$this->assertStringContainsString(
			sprintf( 'per_page of %d or fewer', $result['truncated']['returned'] ),
			$result['truncated']['hint']
		);
		$this->assertStringContainsString( 'If the route supports pagination', $result['truncated']['hint'] );
		$this->assertStringContainsString( 'page', $result['truncated']['hint'] );
		$this->assertStringContainsString( '_fields', $result['truncated']['hint'] );
	}

	public function test_cap_response_data_says_so_when_a_single_list_item_is_over_the_cap(): void {
		$this->set_max_response_bytes( 100 );

		$result = cap_response_data( [ str_repeat( 'z', 200 ), 'small' ] );

		$this->assertSame( [], $result['data'] );
		$this->assertSame( 0, $result['truncated']['returned'] );
		$this->assertSame( 2, $result['truncated']['total'] );
		$this->assertStringContainsString( 'single item is larger than the limit', $result['truncated']['hint'] );
		$this->assertStringContainsString( '_fields', $result['truncated']['hint'] );
		$this->assertStringNotContainsString( 'per_page', $result['truncated']['hint'] );
	}

	public function test_cap_response_data_drops_the_largest_object_fields(): void {
		$this->set_max_response_bytes( 100 );
		$data = [
			'name'   => 'Test site',
			'routes' => array_fill( 0, 50, str_repeat( 'z', 20 ) ),
		];

		$result = cap_response_data( $data );

		$this->assertSame( [ 'name' => 'Test site' ], $result['data'] );
		$this->assertArrayHasKey( 'routes', $result['truncated']['omitted_fields'] );
		$this->assertSame( 'Narrow the response with _fields, per_page, or a more specific route.', $result['truncated']['hint'] );
	}

	public function test_execute_preserves_each_oversized_batch_status_without_replaying_the_request(): void {
		$this->set_max_response_bytes( 100 );
		$server = new WP_REST_Server();
		$server->set_response_data( [
			'responses' => [
				[ 'status' => 200, 'body' => str_repeat( 'x', 200 ) ],
				[ 'status' => 403, 'body' => [ 'code' => 'rest_forbidden' ] ],
			],
		] );
		Functions\expect( 'rest_do_request' )->once()->andReturn( new WP_REST_Response( null, 207 ) );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = execute( [ 'method' => 'POST', 'route' => '/batch/v1' ] );

		$this->assertSame( 207, $result['status'] );
		$this->assertSame( [ 'responses' => [ [ 'status' => 200 ], [ 'status' => 403 ] ] ], $result['data'] );
		$this->assertTrue( $result['truncated']['batch_receipt'] );
	}

	public function test_execute_preserves_skipped_items_in_an_oversized_batch_validation_failure(): void {
		$this->set_max_response_bytes( 100 );
		$server = new WP_REST_Server();
		$server->set_response_data( [
			'failed'    => 'validation',
			'responses' => [ null, [ 'status' => 400, 'body' => str_repeat( 'x', 200 ) ] ],
		] );
		Functions\expect( 'rest_do_request' )->once()->andReturn( new WP_REST_Response( null, 207 ) );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = execute( [ 'method' => 'POST', 'route' => '/batch/v1/' ] );

		$this->assertSame( [ 'failed' => 'validation', 'responses' => [ null, [ 'status' => 400 ] ] ], $result['data'] );
		$this->assertTrue( $result['truncated']['batch_receipt'] );
	}

	public function test_execute_applies_fields_when_requested(): void {
		$response = new WP_REST_Response( null, 200 );

		Functions\when( 'rest_do_request' )->justReturn( $response );
		Functions\when( 'rest_get_server' )->justReturn( new WP_REST_Server() );
		Functions\expect( 'rest_filter_response_fields' )->once()->andReturn( $response );

		$result = execute( [
			'method' => 'GET',
			'route'  => '/wp/v2/posts',
			'params' => [ '_fields' => 'id,title' ],
		] );

		$this->assertSame( 200, $result['status'] );
	}

	public function test_execute_reports_truncation(): void {
		$this->set_max_response_bytes( 20 );

		$server = new WP_REST_Server();
		$server->set_response_data( array_fill( 0, 50, 'padding' ) );

		$response = new WP_REST_Response( null, 200 );
		Functions\when( 'rest_do_request' )->justReturn( $response );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = execute( [ 'method' => 'GET', 'route' => '/wp/v2/posts' ] );

		$this->assertArrayHasKey( 'truncated', $result );
		$this->assertSame( 'response_too_large', $result['truncated']['reason'] );
		$this->assertNotEmpty( $result['truncated']['hint'] );
	}

	public function test_continuation_checks_identity_offsets_and_the_encoded_chunk_cap(): void {
		$this->set_max_response_bytes( 64 );
		$input    = [ 'method' => 'GET', 'route' => '/wp/v2/pages/1' ];
		$response = new WP_REST_Response( null, 200 );
		$data     = [ 'content' => str_repeat( 'café', 40 ) ];
		$digest   = response_digest( $input, $response, $data );
		$input['response_cursor'] = response_cursor( 0, $digest );
		$chunks = '';
		do {
			$result = continue_response( $input, $response, $data );
			$this->assertLessThanOrEqual( 64, strlen( wp_json_encode( $result['data'] ) ) );
			$this->assertSame( strlen( $chunks ), $result['response']['offset'] );
			$chunks .= base64_decode( $result['data'] );
			$input['response_cursor'] = $result['response']['next_cursor'];
		} while ( null !== $input['response_cursor'] );
		$this->assertSame( $data, json_decode( $chunks, true ) );

		$input['response_cursor'] = response_cursor( 0, $digest );
		Functions\when( 'get_current_user_id' )->justReturn( 2 );
		$this->assertSame( 409, continue_response( $input, $response, $data )['status'] );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_current_blog_id' )->justReturn( 2 );
		$this->assertSame( 409, continue_response( $input, $response, $data )['status'] );
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		$input['response_cursor'] = response_cursor( strlen( $chunks ), $digest );
		$this->assertSame( 400, continue_response( $input, $response, $data )['status'] );
		$input['response_cursor'] = 'invalid';
		$this->assertSame( 400, continue_response( $input, $response, $data )['status'] );
	}

	/**
	 * Builds a condensed index the size of a site running many plugins:
	 * a few core namespaces plus one with hundreds of routes.
	 */
	private function large_index( int $plugin_routes = 800 ): array {
		$routes = [
			'/'                                       => [ 'GET' ],
			'/wp/v2'                                  => [ 'GET' ],
			'/wp/v2/posts'                            => [ 'GET', 'POST' ],
			'/wp/v2/block-patterns/patterns'          => [ 'GET' ],
			'/wp/v2/global-styles/(?P<id>[\/\d+]+)' => [ 'GET', 'POST', 'PUT', 'PATCH' ],
			'/jetpack/v4'                             => [ 'GET' ],
			'/jetpack/v4/stats-app'                   => [ 'GET' ],
			'/jetpack/v4/stats-app/site'              => [ 'GET' ],
		];

		for ( $i = 0; $i < $plugin_routes; $i++ ) {
			$routes[ "/jetpack/v4/module/$i/(?P<id>[\\d]+)" ] = [ 'GET', 'POST', 'DELETE' ];
		}

		return [
			'name'       => 'Big site',
			'namespaces' => [ 'wp/v2', 'jetpack/v4', 'jetpack/v4/stats-app' ],
			'routes'     => array_map( static fn ( array $methods ) => [ 'methods' => $methods ], $routes ),
		];
	}

	public function test_execute_summarises_the_index_by_namespace_when_the_route_list_is_too_large(): void {
		$this->set_max_response_bytes( 5000 );

		$server = new WP_REST_Server();
		$server->set_response_data( $this->large_index() );

		Functions\when( 'rest_do_request' )->justReturn( new WP_REST_Response( null, 200 ) );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = execute( [ 'method' => 'GET', 'route' => '/' ] );

		$this->assertArrayNotHasKey( 'routes', $result['data'] );
		$this->assertSame( [ 'wp/v2', 'jetpack/v4', 'jetpack/v4/stats-app' ], $result['data']['namespaces'] );
		$this->assertSame(
			[
				'wp/v2'                => 4,
				'jetpack/v4'           => 801,
				'jetpack/v4/stats-app' => 2,
			],
			$result['data']['route_counts']
		);
		$this->assertSame( 'response_too_large', $result['truncated']['reason'] );
		$this->assertStringContainsString( 'GET /wp/v2', $result['truncated']['hint'] );
		$this->assertLessThanOrEqual( 5000, strlen( json_encode( $result['data'] ) ) );
	}

	public function test_execute_returns_the_whole_index_when_it_fits(): void {
		$this->set_max_response_bytes( 500000 );

		$index  = $this->large_index();
		$server = new WP_REST_Server();
		$server->set_response_data( $index );

		Functions\when( 'rest_do_request' )->justReturn( new WP_REST_Response( null, 200 ) );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = execute( [ 'method' => 'GET', 'route' => '/' ] );

		$this->assertArrayNotHasKey( 'truncated', $result );
		$this->assertCount( count( $index['routes'] ), $result['data']['routes'] );
		$this->assertSame( [ 'GET' ], $result['data']['routes']['/wp/v2/block-patterns/patterns'] );
	}

	public function test_cap_route_index_leaves_a_small_index_alone(): void {
		Functions\when( 'apply_filters' )->alias( static fn ( $tag, $value ) => $value );

		$index = $this->large_index( 3 );

		$this->assertSame( [ 'data' => $index ], cap_route_index( $index ) );
	}

	public function test_route_namespace_prefers_the_longest_namespace(): void {
		$namespaces = [ 'wp/v2', 'jetpack/v4', 'jetpack/v4/stats-app' ];

		$this->assertSame( 'jetpack/v4/stats-app', route_namespace( '/jetpack/v4/stats-app/site', $namespaces ) );
		$this->assertSame( 'jetpack/v4', route_namespace( '/jetpack/v4/stats-app-thing', $namespaces ) );
		$this->assertSame( 'wp/v2', route_namespace( '/wp/v2', $namespaces ) );
		$this->assertNull( route_namespace( '/', $namespaces ) );
		$this->assertNull( route_namespace( '/oauth2/authorize', $namespaces ) );
	}

	public function test_condense_routes_keeps_paths_and_methods(): void {
		$data = [
			'name'   => 'Test site',
			'routes' => [
				'/wp/v2/posts' => [
					'namespace' => 'wp/v2',
					'methods'   => [ 'GET', 'POST' ],
					'endpoints' => [ [ 'args' => [ 'per_page' => [ 'type' => 'integer' ] ] ] ],
				],
			],
		];

		$result = condense_routes( $data );

		$this->assertSame( [ '/wp/v2/posts' => [ 'GET', 'POST' ] ], $result['routes'] );
		$this->assertSame( 'Test site', $result['name'] );
	}

	public function test_condense_routes_leaves_other_responses_alone(): void {
		$data = [ 'id' => 1, 'title' => 'Hello' ];

		$this->assertSame( $data, condense_routes( $data ) );
	}

	public function test_execute_describes_a_route_for_options(): void {
		$server = new WP_REST_Server();
		$server->set_routes( [
			'/wp/v2/posts' => [
				[ 'methods' => [ 'GET' => true, 'POST' => true ] ],
			],
		] );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = execute( [ 'method' => 'OPTIONS', 'route' => '/wp/v2/posts' ] );

		$this->assertSame( 200, $result['status'] );
		$this->assertSame( [ 'GET', 'POST' ], $result['data']['methods'] );
		$this->assertArrayNotHasKey( 'guidance', $result );
	}

	public function test_execute_options_adds_guidance_for_site_config_routes(): void {
		$server = new WP_REST_Server();
		$server->set_routes( [
			'/wp/v2/settings' => [
				[ 'methods' => [ 'GET' => true, 'POST' => true ] ],
			],
		] );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = execute( [ 'method' => 'OPTIONS', 'route' => '/wp/v2/settings' ] );

		$this->assertSame( 'This changes site settings or access. Confirm with the user before calling, and say what will change.', $result['guidance'] );
	}

	public function test_execute_options_adds_guidance_for_irreversible_routes(): void {
		$server = new WP_REST_Server();
		$server->set_routes( [
			'/wp/v2/users/(?P<id>\d+)' => [
				[ 'methods' => [ 'GET' => true, 'DELETE' => true ] ],
			],
		] );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = execute( [ 'method' => 'OPTIONS', 'route' => '/wp/v2/users/5' ] );

		$this->assertSame( 'This cannot be undone. Confirm with the user before calling, and say exactly what will be removed.', $result['guidance'] );
	}

	public function test_execute_options_applies_the_route_guidance_filter(): void {
		// route_guidance() is the extension point, not any one guidance
		// source — this proves the filter fires with the assembled text, the
		// route, and the handlers, and that a hooked callback's return value
		// wins. What a hooked callback actually does (e.g. the status-field
		// example in inc/status-field-guidance.php) is that module's own
		// concern, tested in its own suite.
		$server = new WP_REST_Server();
		$server->set_routes( [
			'/wp/v2/posts' => [
				[ 'methods' => [ 'GET' => true, 'POST' => true ] ],
			],
		] );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		Functions\when( 'apply_filters' )->alias(
			static function ( string $tag, $value, ...$args ) {
				if ( 'hm_rest_ability_route_guidance' !== $tag ) {
					return $value;
				}

				[ $route, $handlers ] = $args;

				return $value . '|' . $route . '|' . ( isset( $handlers[0] ) ? 'has-handlers' : 'no-handlers' );
			}
		);

		$result = execute( [ 'method' => 'OPTIONS', 'route' => '/wp/v2/posts' ] );

		$this->assertSame( '|/wp/v2/posts|has-handlers', $result['guidance'] );
	}

	public function test_execute_reports_an_unknown_route_for_options(): void {
		$server = new WP_REST_Server();
		$server->set_routes( [] );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = execute( [ 'method' => 'OPTIONS', 'route' => '/nope' ] );

		$this->assertSame( 404, $result['status'] );
		$this->assertNotEmpty( $result['error'] );
		$this->assertSame( [], $result['suggestions'] );
	}

	public function test_execute_names_close_matches_for_an_unknown_route_for_options(): void {
		$server = new WP_REST_Server();
		$server->set_routes( [
			'/wp/v2'                                                => [ [ 'methods' => [ 'GET' => true ] ] ],
			'/wp/v2/global-styles/themes/(?P<stylesheet>[^\/:<>\*\?"\|]+(?:\/[^\/:<>\*\?"\|]+)?)' => [ [ 'methods' => [ 'GET' => true ] ] ],
			'/wp/v2/global-styles/(?P<id>[\/\d+]+)'               => [ [ 'methods' => [ 'GET' => true ] ] ],
		] );
		Functions\when( 'rest_get_server' )->justReturn( $server );

		$result = execute( [ 'method' => 'OPTIONS', 'route' => '/wp/v2/global-styles' ] );

		$this->assertSame( 404, $result['status'] );
		$this->assertSame(
			[ '/wp/v2/global-styles/{id}', '/wp/v2/global-styles/themes/{stylesheet}' ],
			$result['suggestions']
		);
		$this->assertStringContainsString( 'Did you mean: /wp/v2/global-styles/{id}, /wp/v2/global-styles/themes/{stylesheet}?', $result['error'] );
	}

	public function test_filter_mcp_server_config_namespaces_by_site(): void {
		Functions\when( 'get_bloginfo' )->justReturn( 'My Site' );
		Functions\when( 'sanitize_title' )->justReturn( 'my-site' );

		$config = filter_mcp_server_config( [] );

		$this->assertSame( 'mcp-my-site', $config['server_id'] );
		$this->assertSame( 'My Site MCP Server', $config['server_name'] );
		$this->assertSame( 'mcp-my-site', $config['server_route'] );
	}

	public function test_filter_mcp_server_config_exposes_the_abilities_as_tools(): void {
		Functions\when( 'get_bloginfo' )->justReturn( 'My Site' );
		Functions\when( 'sanitize_title' )->justReturn( 'my-site' );

		$config = filter_mcp_server_config( [ 'tools' => [ 'mcp-adapter/execute-ability' ] ] );

		$this->assertSame(
			[ 'mcp-adapter/execute-ability', 'rest-api/read', 'rest-api/write', 'rest-api/delete' ],
			$config['tools']
		);
	}

	public function test_filter_mcp_server_config_does_not_duplicate_the_tools(): void {
		Functions\when( 'get_bloginfo' )->justReturn( 'My Site' );
		Functions\when( 'sanitize_title' )->justReturn( 'my-site' );

		$config = filter_mcp_server_config( [ 'tools' => [ 'rest-api/read', 'rest-api/write', 'rest-api/delete' ] ] );

		$this->assertSame( [ 'rest-api/read', 'rest-api/write', 'rest-api/delete' ], $config['tools'] );
	}
}

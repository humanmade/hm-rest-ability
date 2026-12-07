# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed

- Tell clients about partial content edits where they will see it. The `rest-api/write` description and its `params` description now name `_content_edits` and `_content_sha256`, and a response that carries `content_sha256` also carries `guidance` on how to use it. Before, only `OPTIONS` guidance and the output schema mentioned them, and agents that went straight to a `GET` resent whole posts. In `inc/rest-api-abilities.php`.

## [1.1.0] - 2026-11-18

### Added

- Change part of a post's content without sending all of it. `rest-api/write` takes `_content_edits`, a list of `{old_string, new_string, expected_matches}`, and `_content_sha256` in place of `content`. The server applies the edits and sends a normal write, so permission checks, the policy filter and confirmation apply as usual. It saves nothing when the content changed since it was read, when a match count is not `expected_matches`, or when the edits would break the nesting of block comments. Responses that include `content.raw` now carry its `content_sha256`, and `OPTIONS` on routes with block content describes the params. In `inc/content-edits.php`.

### Fixed

- Rate a write or delete as `site-config` or `irreversible` when the route's own permission check asks for a capability that changes the site or its users, such as `install_plugins`, `activate_plugins`, `edit_theme_options` or `manage_options`. A plugin's own installer, theme switcher or settings route was rated `routine`, so it ran without asking the user to confirm. The `hm_rest_ability_route_risk` filter gets the checked capabilities as a fifth argument. In `inc/route-risk.php` and `inc/confirmation.php`.
- Match site-config routes without regard to case, as WordPress matches routes. `POST /WP/v2/Settings` reached the settings endpoint but was rated `routine`. In `inc/route-risk.php`.
- Rate writes to `/wp/v2/menu-items`, `/wp/v2/navigation`, `/wp/v2/widgets` and `/wp/v2/sidebars` as `site-config`, like `/wp/v2/menus`.

## [1.0.3] - 2026-11-11

### Added

- Continue oversized GET responses with bounded base64-encoded JSON chunks. Cursors pin the request, site, user and complete response; changed responses return 409 and each call rechecks native permissions. Truncated responses include the full data SHA-256 so clients can verify a readback after a write without repeating it.
- Turn the plugin off when core disables AI. On WordPress 7.0 and later, `wp_supports_ai()` is false when the `WP_AI_SUPPORT` constant is false or a `wp_supports_ai` filter returns false, and the plugin then registers no abilities, MCP tools or filters. It checks on `after_setup_theme`, so filters added by plugins and themes count; it runs before the REST request is authenticated, so a filter can't depend on the current user. Earlier WordPress versions have no such switch and load the plugin as before. In `hm-rest-ability.php`.
- Declare an output schema on `rest-api/read`, `rest-api/write` and `rest-api/delete`, so MCP clients see `outputSchema` for `rest-api-read`, `rest-api-write` and `rest-api-delete` in `tools/list`. It describes `status`, `headers`, `data`, `truncated`, `error`, `suggestions` and `guidance`, with every property optional and extra properties allowed. In `inc/rest-api-abilities.php` and `inc/confirmation.php`.

### Fixed

- Preserve each native item status when an oversized core REST batch response loses its item bodies and headers.
- Honour `_embed` using WordPress’s native embed parser and response conversion, including selective relations.

### Changed

- Give a truncated list a concrete hint: if the route supports pagination, ask for a `per_page` of at most the number of items returned and step through with `page`, or narrow each item with `_fields`. When a single item is over the limit, the hint says so and points at `_fields`. Truncated objects and strings keep the generic hint. In `inc/rest-api-abilities.php`.

## [1.0.2] - 2026-10-29

### Changed

- Treat the client's Accept as the confirmation for a risky call. The confirmation form no longer has a "Yes, delete it" or "Yes, make this change" box, which some clients showed as a small checkbox next to Accept, so a user could press Accept with the box unticked and the call was refused. A decline, a cancel, a missing answer and an accept with `confirm: false` now each get their own message, so an agent can tell them apart. The last one also has its own error code, `rest_ability_confirmation_unticked`. In `inc/confirmation.php`.

### Fixed

- Treat a `permission_callback` that returns `null` as a denial, as core does. Before, the permission check allowed the call, so the policy filter and the confirmation prompt ran for a call that core then refused. In `inc/rest-api-abilities.php`.
- Name the param in front of a validation reason that doesn't mention it, such as core's generic "Invalid parameter.", so a client can tell which reason goes with which param. In `inc/rest-api-abilities.php`.

## [1.0.1] - 2026-10-29

### Fixed

- Validate and sanitize a call's params before running the endpoint's own permission check, as core's `WP_REST_Server::dispatch()` does. A permission check that reads a sanitized param saw the raw value instead, so `GET /wp/v2/plugins/<dir>/<file>` failed with "Plugin not found." and the tools could not read, activate, deactivate or delete a single plugin. Params that fail validation now return core's `rest_invalid_param` or `rest_missing_callback_param` error from the permission check, with the reason for each invalid param in the message. In `inc/rest-api-abilities.php`.

## [1.0.0] - 2026-10-05

### Added

- Ask the user to confirm risky calls through MCP elicitation, when the client supports it (MCP 2026-07-28). Every `rest-api-delete` call asks, and so does a `rest-api-write` call to a site-config route such as `/wp/v2/settings`, `/wp/v2/users` or `/wp/v2/plugins`. The first call returns a confirmation form that describes the change and how risky it is, and the call runs only when the retry carries an accepted answer and a signed, unexpired `requestState` for the same user, route and params. Routine writes, and clients without elicitation support, run straight away, as before. The new `hm_rest_ability_needs_confirmation` filter changes which calls ask. In `inc/confirmation.php`.

### Changed

- Require PHP 8.2 or later, the oldest PHP version that still gets security fixes. The plugin header and `composer.json` said PHP 7.4, but the code has used PHP 8.0 union return types for a while, so it could not load on PHP 7.4 anyway. CI already tests PHP 8.2 to 8.4.
- Require MCP Adapter 0.7.0 or later: `composer.json` now requires `wordpress/mcp-adapter ^0.7.0` and the Playground blueprint installs the v0.7.0 release.
- Hide `rest-api/write` and `rest-api/delete` from the generic `mcp-adapter-execute-ability` tool, so neither can skip the confirmation. They are served as the `rest-api-write` and `rest-api-delete` tools instead, and each checks the HTTP method against its own list, so the write tool refuses a `DELETE` and the delete tool refuses a `POST`. In `inc/confirmation.php`.

## [0.6.0] - 2026-10-01

### Added

- Name close matches for an unknown route. Asking for `/wp/v2/patterns` or a bare `/wp/v2/global-styles` now returns a `rest_no_route` error listing the nearest registered routes, such as `/wp/v2/block-patterns/patterns` and `/wp/v2/global-styles/{id}`, with URL parameters shown as `{name}` placeholders, plus a pointer to `GET /` and `GET /<namespace>`. The `OPTIONS` result for an unknown route carries the same list under `suggestions`. In `inc/route-suggestions.php`.
- Return a `rest_no_method` error, naming the methods a route does accept, when the route exists but doesn't take the one requested. Before, that case was reported as no route at all.
- Add guidance to `OPTIONS` output for core's design routes: where the global styles `{id}` and theme `{stylesheet}` come from, and which of `/wp/v2/block-patterns/patterns` and `/wp/v2/blocks` holds registered versus synced patterns. In `inc/design-route-guidance.php`.
- Add `GET /hm-rest-ability/v1/url-lookup`, which returns the `id` and `type` of the post, page or file at a URL, with a `self` link to its REST resource. It accepts a full URL, a path, or the same URL on another host. Reported in QA, where searching for a full URL returned no results.

### Changed

- Keep route discovery working on a site whose condensed route list exceeds the response cap. The index now swaps the list for a count of routes per namespace and says to call `GET /<namespace>` for one namespace at a time, instead of dropping the whole list as the largest field.
- Mention `GET /wp/v2` and the unknown-route suggestions in the `rest-api/read` tool description.

## [0.5.0] - 2026-09-22

### Added

- Add a guidance note to `OPTIONS` output for a route whose `content` field
  holds block markup, e.g. `/wp/v2/posts` — it says the field holds WordPress
  block markup and points at `GET /wp/v2/block-types` for the blocks that
  site has registered. Detected from the route's schema, in
  `inc/content-field-guidance.php`.
- Ship an opt-in skill file, `skills/wordpress-block-content/SKILL.md`, for
  agent harnesses that read them. It covers route lookup, block markup and
  media upload through these abilities, and points at the `wesper` and
  `block-runner` npm packages, with a fallback for when they aren't
  installed. Nothing in the plugin's own tool output names them. The skill
  is `export-ignore`d, so it stays out of the release ZIP.

### Removed

- OAuth2 discovery endpoints (`/.well-known/oauth-authorization-server`,
  `/.well-known/oauth-protected-resource`). This is being upstreamed to
  [WP-API/OAuth2](https://github.com/WP-API/OAuth2) instead, where it fits
  better than as a standalone feature of this plugin.

## [0.4.0] - 2026-09-15

### Added

- Make the `guidance` text an `OPTIONS` response carries filterable with
  `hm_rest_ability_route_guidance`, so a site can add its own advice for a
  route beyond the built-in risk-tier guidance.
- Add a guidance note to `OPTIONS` output for a route with a publishable
  `status` field, e.g. `/wp/v2/posts` — creating an item there already
  defaults to `draft` when `status` is omitted, so a client is told not to
  set it to `publish` unless the user asked for that. This is a built-in
  example of using the new `hm_rest_ability_route_guidance` filter, in
  `inc/status-field-guidance.php`.

### Changed

- **Breaking:** split the `rest-api/call` ability into `rest-api/read` (`GET`,
  `OPTIONS`), `rest-api/write` (`POST`, `PUT`, `PATCH`), and `rest-api/delete`
  (`DELETE`). `rest-api/call` no longer exists — there is no deprecated alias.
  This lets an MCP client gate each kind of request separately, and gives each
  tool an honest `readOnlyHint` / `destructiveHint` / `idempotentHint`, instead
  of the previous single tool's static worst-case annotations.

## [0.3.0] - 2026-09-15

### Added

- Expose the abilities as first-class MCP tools through the MCP Adapter, so
  an MCP client sees them as named tools rather than one generic call.
- Add a `media/upload` ability for file uploads, limited by the site's own
  upload limit rather than a fixed size.
- Give clients a usable way to discover routes: `GET /` lists every route
  and the methods it accepts, and `OPTIONS` on a route describes its
  parameters.
- Cap `rest-api/call` responses at 50,000 bytes, filterable with
  `hm_rest_ability_max_response_bytes`, and pass `_fields` through so a
  client can narrow a response instead of hitting the cap.

## [0.2.0] - 2026-09-04

### Fixed

- Serve the `.well-known` discovery documents when the request path has a
  trailing slash, so hosts that redirect extensionless paths no longer turn
  discovery into a 404. (Superseded in 0.5.0, which removes these endpoints.)

## [0.1.0] - 2026-08-27

### Added

- Initial release, extracted from `humanmade/hmn.md`.
- OAuth2 discovery endpoints (RFC 8414, RFC 9728) for MCP client
  auto-discovery.
- `rest-api/call` ability for dispatching internal WordPress REST API
  requests from MCP clients.

[Unreleased]: https://github.com/humanmade/hm-rest-ability/compare/v1.1.0...HEAD
[1.1.0]: https://github.com/humanmade/hm-rest-ability/compare/v1.0.3...v1.1.0
[1.0.3]: https://github.com/humanmade/hm-rest-ability/compare/v1.0.2...v1.0.3
[1.0.2]: https://github.com/humanmade/hm-rest-ability/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/humanmade/hm-rest-ability/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/humanmade/hm-rest-ability/compare/v0.6.0...v1.0.0
[0.6.0]: https://github.com/humanmade/hm-rest-ability/compare/v0.5.0...v0.6.0
[0.5.0]: https://github.com/humanmade/hm-rest-ability/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/humanmade/hm-rest-ability/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/humanmade/hm-rest-ability/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/humanmade/hm-rest-ability/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/humanmade/hm-rest-ability/releases/tag/v0.1.0

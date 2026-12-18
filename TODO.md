# NexusSpace TODO

Working backlog — 13 November 2026. Based on the timeline and source review;
unchecked audit items are work to verify, not confirmed vulnerabilities.

## 1. Security — before public hosting

- [x] Audit authorization on action and JSON endpoints. Profile, customization, background, status, song, and connection writes derive the owner from the authenticated session; post and comment mutations check post/comment ownership; message edits/deletes bind sender and recipient and require a current mutual friendship; notification reads bind the recipient; admin moderation and appeals check role/ownership. Regression coverage rejects cross-account profile edits, message-recipient edits, and post-owner bypasses while confirming the actual message sender can edit (`tests/message_status_visibility_http_test.php`, `tests/post_media_authorization_http_test.php`).
- [x] Finish end-to-end privacy coverage across feeds, comments, search, messages, notifications, previews, and activity. HTTP tests cover public/friends/hidden status audiences; public/friends-only posts; comments and comment notifications; search, profile, activity, media, message polling, and notification behavior under blocks in both directions. The Messages page is covered for hidden and friends-only custom statuses, non-friend access, and blocks in either direction (`tests/message_status_visibility_http_test.php`, `tests/post_media_authorization_http_test.php`).
- [x] Verify idle and absolute authenticated-session expiry, logout invalidation on cookie replay, and production Secure-cookie behavior behind a simulated TLS proxy (`tests/session_lifecycle_http_test.php`). Verify the hosted HTTP-to-HTTPS redirect and actual proxy configuration when production hosting is available.
- [x] Audit custom HTML/CSS sanitization for stored XSS, unsafe URLs, SVG/MathML, attributes, CSS escapes, and profile scoping. Blocked `image-set()` URL loading; kept the strict DOM allowlist instead of adding HTML Purifier because this editor accepts only limited presentational markup and still needs app-specific CSS scoping.
- [x] Audit output escaping and SQL queries throughout the app; retain prepared statements for user-controlled values.
- [ ] Review browser CSP reports on the dashboard, profile, and Messages pages. Source review already found inline style attributes and generated profile style blocks; account for those and any other required resources before enforcing the policy. Account for Spotify embeds, media, custom profiles, and inline scripts/styles.
- [ ] Confirm equivalent protections on the production web server.
- [ ] Configure and verify the hosted production database account and secret outside the source tree. Local Laragon now uses a rotated external secret and least-privilege app account; hosted setup still needs production credentials and verification.
- [x] Require HTTPS app and OAuth callback URLs in production, document hosted callback setup, and explicitly preserve outbound TLS certificate and hostname verification. Configure the production web server's HTTP-to-HTTPS redirect when deploying.
- [x] Show safe errors to users and log useful diagnostics without tokens, API keys, authorization codes, or passwords. Disable public PHP stack traces in production.
- [x] Add focused regression tests for authorization, CSRF, audiences, blocking, sanitizer bypasses, and upload validation (`tests/` HTTP suites plus the sanitizer and upload unit tests).

## 2. Account connections

- [ ] FIX STEAM: Resolve the OpenID login redirect returning Steam's Access Denied page, then verify the callback with an interactive Steam account.
- [x] Verify local Spotify and Steam connect/reconnect initiation, CSRF/session binding, account-scoped disconnect, and shared Steam IDs across NexusSpace accounts (`tests/message_status_visibility_http_test.php`). Fixed OAuth-request cleanup to compare expiry timestamps in UTC; local MySQL runs in Riga time while PHP stores these expiries in UTC.
- [ ] Complete Spotify provider callback/reconnect, token refresh, live activity, song search, and actual browser playback checks. These require an interactive Spotify account and a browser; the local HTTP test only verifies safe OAuth initiation, and the playback JS test could not run because Node.js is unavailable in this environment.
- [ ] Complete Steam provider callback/reconnect and live game-activity checks with an interactive Steam account. Local shared-ID storage and account-scoped disconnect are verified; live provider activity is not.
- [x] Test custom status, Spotify, and Steam visibility independently for owner, friend, stranger, and both block directions. The supported audience choices are Friends and Hidden (`tests/message_status_visibility_http_test.php`).

## 3. Finish the planned social features

- [x] Verify notification creation, read/unread state, destinations, deduplication, and deleted or inaccessible content. HTTP coverage checks comment and message destinations, unread/read/read-all state, deduplication, removal of deleted-message and deleted-comment notifications, admin-removed posts, and notifications hidden by friendship/block privacy (`tests/post_media_authorization_http_test.php`, `tests/message_status_visibility_http_test.php`). The notification feed and unread count now omit notifications whose message/comment entity was deleted or no longer exists.

## 4. Profile customization and visual polish

- [x] Match the dashboard sidebar's 280px desktop baseline to Messages and the profile; it already includes profile access, notifications/search/status, friends, appearance/settings, and account actions.
- [ ] Add an optional night mode theme.
- [x] Add whole-site color palettes to the dashboard, Messages, and profile editing options.
- [x] Update `docs/profile-customization-map.md` where it no longer matches the implementation.
- [x] Audit keyboard navigation, focus indicators, accessible names, contrast, and reduced-motion behavior; add site-wide focus rings and reduced-motion handling, expose focus on hidden profile appearance radios, and darken low-contrast labels and blue controls.
- [ ] Review dashboard, profile, Messages, and Settings for consistent spacing and retro styling.
- [ ] Revisit dashboard notification placement; the button is temporarily hidden only while the appearance editor is open (`assets/js/dashboard.js`, `assets/css/style.css`).
- [ ] Responsīvs dizains — review and adjust Dashboard, Profile, Messages, and Settings for mobile and tablet layouts.

## 5. Reliability, setup, and performance

- [ ] Review the profile data schema and consider a dedicated table for profile appearance settings such as backgrounds; plan a safe migration before moving existing fields.
- [ ] Reconcile the fresh schema and migration documentation, including the shared-Steam-account migration. Fresh installs must not rerun historical migrations.
- [ ] Test fresh installation and upgrades separately, including MySQL/MariaDB compatibility.
- [ ] Profile polling frequency and queries; pause unnecessary background polling and prevent overlapping requests.
- [ ] Check indexes and pagination with larger message, friend, post, comment, and notification datasets. Add `messages_changes` to existing databases with `database/20261204_add_messages_changes_index.sql`; fresh installs already include it.
- [ ] Define upload/storage limits and cleanup for expired OAuth requests, drafts/revisions, and unused media.
- [ ] Add a database/upload backup and restore procedure and test restoration.
- [ ] Run an end-to-end pass with two accounts after the planned like removal: register, log in, friend request, accept, message, post, comment, reply, block, unblock, and log out.
- [ ] Prepare demonstration accounts/content and a short final demo flow.

## 6. Qualification documentation

- [ ] Complete the Latvian and English abstracts and generate the contents page from final headings and page numbers.
- [ ] Match the Myura World example's A4 page setup, cover layout and date placement, heading hierarchy, paragraph and table formatting, figure/table captions, page numbering, and numbered references.
- [ ] Reconcile requirements with the current NexusSpace implementation and planned changes; distinguish completed features from future work and resolve contradictions such as post likes and password length.
- [ ] Complete system modeling with architecture, database/entity descriptions, and relevant use-case, sequence, and component diagrams.
- [ ] Complete the user guide with verified installation/access steps and annotated screenshots of the main workflows.
- [ ] Complete test examples with scenarios, expected results, observed results, and evidence for core account, profile, friendship, post, comment, messaging, privacy, and integration features.
- [ ] Write conclusions based on the completed requirements and test results; complete the glossary, reference list, and appendices, including checking every in-text citation against the bibliography.
- [ ] Replace remaining instructional placeholders, correct figure descriptions and captions, and remove or redact configuration details in screenshots.

## 7. User feedback (translated)

- [ ] Give the admin side of NexusSpace more focused development time; review current admin workflows and prioritize the management and moderation tools that are still missing.

## Suggested next task

Review the report-only Content Security Policy in a browser on the dashboard, profile,
and Messages pages, then verify the hosted HTTP-to-HTTPS redirect and production
server configuration before deployment.



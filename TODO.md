# NexusSpace TODO

Working backlog — 13 November 2026. Based on the timeline and source review;
unchecked audit items are work to verify, not confirmed vulnerabilities.

## 1. Security — before public hosting

- [ ] Audit authorization on every action and JSON endpoint: users must only edit their own profiles, posts, messages, backgrounds, and connections.
- [ ] Test public/friends/private audiences and blocking across feeds, comments, search, messages, notifications, previews, and activity endpoints.
- [ ] Verify authenticated session expiry, logout invalidation, and production HTTPS/proxy configuration end to end.
- [ ] Audit custom HTML/CSS sanitization for stored XSS, unsafe URLs, SVG/MathML, attributes, CSS escapes, and styles escaping the profile. Decide whether to replace the custom sanitizer with a maintained library; the original plan names HTML Purifier.
- [ ] Audit output escaping and SQL queries throughout the app; retain prepared statements for user-controlled values.
- [ ] Review browser CSP reports on the dashboard, profile, and Messages pages. Source review already found inline style attributes and generated profile style blocks; account for those and any other required resources before enforcing the policy. Account for Spotify embeds, media, custom profiles, and inline scripts/styles.
- [ ] Confirm equivalent protections on the production web server.
- [ ] Configure and verify the production database account and secret outside the source tree.
- [ ] Use HTTPS and production callback URLs when hosted. Preserve certificate verification for outbound requests.
- [ ] Show safe errors to users and log useful diagnostics without tokens, API keys, authorization codes, or passwords. Disable public PHP stack traces in production.
- [ ] Add focused regression tests for authorization, CSRF, audiences, blocking, sanitizer bypasses, and upload validation.

## 2. Account connections

- [ ] Verify Spotify connect, reconnect, disconnect, token refresh, current activity, song search, and playback through the browser.
- [ ] Verify Steam connect, reconnect, disconnect, game activity, and one Steam account shared by multiple NexusSpace accounts.
- [ ] Test status visibility independently for custom status, Spotify, and Steam, as owner/friend/stranger/blocked user.

## 3. Finish the planned social features

- [ ] Consider a privacy-respecting profile visitor history as a replacement for profile-view notifications.
- [ ] Verify notification creation, read/unread state, destinations, deduplication, and deleted or inaccessible content.

## 4. Profile customization and visual polish

- [x] Match the dashboard sidebar's 280px desktop baseline to Messages and the profile; it already includes profile access, notifications/search/status, friends, appearance/settings, and account actions.
- [ ] Add an optional night mode theme.
- [x] Add whole-site color palettes to the dashboard, Messages, and profile editing options.
- [x] Update `docs/profile-customization-map.md` where it no longer matches the implementation.
- [x] Audit keyboard navigation, focus indicators, accessible names, contrast, and reduced-motion behavior; add site-wide focus rings and reduced-motion handling, expose focus on hidden profile appearance radios, and darken low-contrast labels and blue controls.
- [ ] Review dashboard, profile, Messages, and Settings for consistent spacing and retro styling.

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


## Suggested next task

Continue the authorization, output-escaping, and custom HTML/CSS audits. Review
the report-only Content Security Policy in a browser on the dashboard, profile,
and Messages pages, then verify session expiry, logout, and production HTTPS/server
configuration before deployment.

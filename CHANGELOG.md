# Changelog

All notable changes to JauntyM Messenger are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 1.3.10

### Fixed
- A member who blocked someone and then hid that conversation had no way left to unblock
  them. The existing conversation with a blocked member can now always be opened again:
  the member search keeps members you have blocked (it still leaves out members who have
  blocked you), and "New message" or the "Message" button on a username opens the existing
  conversation, where "Unblock user" is. Sending stays refused while the block stands, and
  no new conversation is created with a blocked member.
- Hidden conversations can always be brought back: the conversation list shows a
  "Hidden conversations" entry when there are any, and choosing one restores and opens it.
  This also works for members who cannot start conversations.
- Messages are parsed in a mode of their own, so the board's minimum and maximum
  "characters per post" no longer apply to chat messages. Previously a message shorter than
  the minimum was stored unparsed (no smilies, BBCode or links), and on some databases a
  message consisting of an emoji could not be sent. The board's other limits for posts
  (font size, image size, smilies, links) still apply, and the parser's message is shown
  to the member instead of being ignored.
- An answer that arrives after the floating dock was closed is ignored, so a conversation
  is no longer marked read behind a closed dock.
- On narrow screens the header of an open conversation, and of "New message", has a back
  button to the conversation list.
- The conversation list is no longer cut off at 60 conversations: "Show more
  conversations" loads the next ones.
- The unread badges in the navigation bar and on the dock button update while the page is
  open, instead of only after a reload.
- Enter no longer sends a message while an input method is still composing text.
- Member search ignores text containing emoji instead of passing it to the database.
- Images in a message stay inside the message bubble, and the thread stays at the newest
  message when an image finishes loading.
- In the floating dock the row with the back arrow stays at the top of a conversation
  instead of scrolling away with the messages.
- The floating dock is no longer shown on the messenger page itself, where its button
  covered the send button on narrow screens.

### Changed
- A tab in the background no longer polls; it catches up when it is shown again.
- New `unhide` action (POST, with the same token check as every other write).
- `hide` now reports an error for a conversation the member is not part of.

## 1.3.9

### Fixed
- A message from the other member is no longer skipped when the member sends one of their
  own before the page has refreshed. The open thread now adds every message it has not
  shown yet at its place by id, instead of only messages newer than the last line, and
  sending a message refreshes the thread at once.
- Sending a message no longer marks the conversation read for the sender, so the other
  member no longer sees "Seen" for a message the sender's page has not displayed. The
  page marks it read once it is on screen.
- A slow answer for a conversation the member has already left is ignored, so the header,
  thread and composer always belong to the conversation on screen. The same applies to a
  message still sending, a "Hide conversation" still in progress and older messages still
  loading when another conversation is opened, and to conversation-list, thread and
  member-search answers that arrive out of order (page and floating dock).
- Sending a message writes the unread counters, the message and the conversation's
  last-message pointer in one transaction, and the pointer only moves to a newer message.
  Sends to one conversation take turns, so message ids follow the order in which messages
  become visible.
- Marking a conversation read locks the member's row while it recounts, so a message
  arriving at the same moment can no longer be lost from the unread counter.
- In a new conversation where both members write at the same moment, the other member's
  first message now appears above the member's own instead of being skipped.
- An older message that the member has loaded and the other member then deletes is
  replaced with the placeholder on the next refresh, not only messages on the newest page.
- Pressing Enter twice quickly no longer sends a message twice, and text typed while a
  message is sending is kept (page and floating dock).
- "Load older messages" clicked twice no longer loads the same page twice.
- The options menu stays open when the thread refreshes.
- Opening a conversation that cannot be opened returns to the placeholder instead of
  leaving an empty thread.
- The floating dock keeps the member's scroll position when its thread refreshes, and
  stays on the conversation list if the member goes back while a message is sending.
- Text placed in HTML attributes by the scripts is escaped for quotes, and the member
  search box is created as a DOM element, so translated strings containing quotes cannot
  break the markup.
- Blocking requires an existing member, and a block requested twice at the same moment
  is no longer an error.
- The minimum search length counts the characters typed rather than their HTML-escaped
  length.
- The ACP limits for the refresh interval, message length and search length are enforced
  when the settings are saved, not only by the form fields.

### Privacy
- Searching members by part of their name now needs the same permission as the member
  list ("Can view profiles, memberlist and online list"). Without it, only an exact
  username finds a member, as when addressing a private message.
- Avatars follow the member's "Display avatars" preference.

## 1.3.8

### Fixed
- An open conversation now updates by message id instead of comparing message counts.
  Previously, once a conversation held 30 or more messages, new messages from the other
  member never appeared in the open thread while the page still marked them read, so the
  sender saw "Seen" for a message the recipient had not seen. The refresh now appends new
  messages, replaces messages the other member deleted with the placeholder, and keeps
  older messages the member has loaded.
- The conversation is marked read only after new messages are on screen, and only up to
  the newest message shown (`read` takes an `upto` message id). A message arriving in the
  meantime stays unread, and the read position never moves backwards.
- Usernames containing `&`, `<`, `>` or `"` are no longer shown HTML-escaped
  ("Tom &amp; Jerry"), and avatar initials skip words that don't start with a letter or
  digit, in any script.
- The maximum message length counts the characters typed, as the text box does, rather
  than their HTML-escaped length.
- The floating dock's member search uses the ACP "Minimum search characters" setting
  instead of a fixed 2.
- When a member is deleted, their conversations, the messages in them and any blocks
  involving them are removed. Conversations whose other member no longer exists no longer
  count towards the unread badge.
- The 1.3.7 upgrade step that merges duplicate conversations now works in batches, so it
  cannot time out on boards with many duplicates.
- Deleting a message updates that one line instead of reloading the thread, and the
  thread's buttons no longer collect duplicate click handlers.

## 1.3.7

### Privacy
- Online status and "last seen" now follow phpBB core rules (`phpbb_show_profile()`):
  a member who enables "Hide my online status", or hides it for a single session at
  login, is shown as offline with no last-seen time unless the viewer has the
  `u_viewonline` permission. Nobody is shown as online when the board's online tracking
  is switched off. Previously the sessions table was read directly, bypassing the
  member's setting.
- Blocking now hides presence in both directions: between two members where either has
  blocked the other, online status, read receipts and typing indicators are no longer
  shown, and typing pings are not recorded.

### Changed
- "You:" (conversation list) and "99+" (unread badge) are now language strings, so they
  can be translated.
- All templates now use Twig syntax throughout (`{{ VAR }}`, `{{ lang('KEY') }}`).
- Opening a conversation no longer marks it read as a side effect of a GET request. The
  client sends a separate POST `read` action, protected like every other write, once
  unread messages are on screen and the tab is visible.
- The conversation list is built from a fixed number of queries instead of several per
  conversation, which matters because it is polled.
- Starting a conversation with yourself now reports "You cannot message yourself."
- Removed the unused `JAUNTYM_M_DELIVERED` language string.

### Fixed
- Two simultaneous requests could create two direct conversations for the same pair of
  members. Conversations now carry a canonical `conv_key` with a unique index, and
  creation runs in a transaction that falls back to the existing conversation if a
  concurrent request wins. The upgrade merges any duplicates already on the board.

## 1.3.6

### Security
- Every state-changing AJAX action (`send`, `start`, `typing`, `delete_message`, `block`,
  `unblock`, `hide`) now requires a POST request carrying a valid link hash. Previously only
  `send` verified the token, so the others could be triggered cross-site with a logged-in
  member's session (e.g. via an `<img>` tag pointing at the AJAX route).
- The JavaScript sends all of those actions as POST with the token attached.
- The AJAX error handler no longer returns raw exception text to the client, which could
  disclose SQL or filesystem paths.

## 1.3.5

- Added explicit integer casts to all remaining ID and timestamp values used in SQL, fully clearing the pre-validator's potential-SQL-injection warnings (no behavioural change; all values were already integers).

## 1.3.4

- Renamed license file to `license.txt` to meet phpBB EPV packaging requirements.
- Added explicit integer casts on ID values used in SQL to satisfy the pre-validator (no behavioural change; values were already integers).

## [1.3.3] - 2026-06-14

### Changed
- Moved all inline `<style>` and `<script>` blocks out of the templates into
  external asset files loaded via `INCLUDECSS` / `INCLUDEJS`, for compliance with
  the phpBB Extension Pre-Validator (EPV):
  - `styles/all/theme/messenger.css`, `styles/all/template/messenger.js`
  - `styles/all/theme/footer_bubble.css`, `styles/all/template/footer_bubble.js`
- Language strings used by JavaScript are now passed via `data-*` attributes
  instead of being interpolated into inline scripts.
- Folded the navigation-badge style into the shared theme stylesheet.

### Added
- `JAUNTYM_M_CLOSE` language string for the chat-bubble close button (was previously
  a hard-coded label).

## [1.3.2] - 2026-06-01

### Added
- `u_jauntym_dm` permission to separately control who can start chats and send
  direct messages.
- Floating chat bubble dock on every page (mini conversation list, mini chat,
  member search) and hover-to-message buttons on usernames.

### Earlier releases

Versions prior to 1.3.2 were development iterations that built out the core
messenger: conversation list, threaded 1:1 chat, read receipts, typing indicators,
BBCode and smilies, soft-delete, block/unblock, hide conversation, and the ACP
settings panel.

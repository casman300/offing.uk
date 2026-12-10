# Plan — handwritten post-it notes

> **Draft, not approved.** This is a plan for the owner to review. Nothing here is a decision until the owner answers the questions at the end and the result becomes its own SPEC section (proposed **§27**), as Shipshape (§25) and Barometer (§26) did. No application code has been written.

*10 December 2026. Follows [the boards/lists/journals brainstorm](Brainstorm-2026-12-boards-lists-journals.md) §3.4 (post-it notes), §3.8 (dashboard widgets) and §5.3 (sketch canvas).*

**The ask, in the owner's words:** "Leave each other little handwritten notes in the app, like a little post-it note, but you handwrite it or draw a little squiggle, rather than leaving a note out if that's not convenient."

---

## 1. Summary

- A **note** is a small square of coloured paper with a drawing and/or a few typed words on it, left for one or more crewmates. It shows up on their Dashboard ("In the offing"). They can **keep** it (it stays on their note wall) or **dismiss** it. That's all you can do with it.
- **It's a message, not a reminder.** No done state, no tick, no due date, no scheduled delivery, no notes to yourself. This is the guard rail that keeps notes on the right side of the to-dos non-goal (§1).
- Drawings are stored as **vector strokes** (small JSON, about 5–20 KB a note) and drawn as SVG by React. That keeps them crisp at any size, needs no image upload pipeline, and stays safe with the CSP. We write our own smoothing (about 60 lines) instead of adding a dependency.
- **Private to the sender and recipients.** Notes never appear in crew views, ICS feeds, `get_briefing`, admin screens or AI connections. Text and strokes are encrypted at rest.
- Push says **"Sam left you a note."** and nothing about what's on it. No email per note.
- Ships dark behind a `notes` StagedFeature at `Rollout::Admins`.

---

## 2. Scope

### v1 (the first flagged release)

- Compose a note on a phone, iPad (finger or Apple Pencil) or desktop (mouse/trackpad): draw, type, or both. Pick a paper colour and ink. Undo last stroke, clear.
- Send to one or more crewmates who have accounts (see §4). "Everyone in Home" is a shortcut that expands to individual recipients when the note is sent.
- Recipient sees new notes at the top of the Dashboard, plus a `/notes` page: **New**, **Kept**, and **Sent**.
- Keep / dismiss / undo-dismiss (10-second toast, like Shipshape). Dismissed notes can be restored from "Recently dismissed" for 30 days.
- **Reply** = start a new note to the sender (recipient prefilled). No threads.
- Optional single **♥ reaction** that the sender sees (Q9).
- The sender can **delete for everyone** at any time.
- Push notification, content-free, coalesced, with an off switch.
- Quietly **mute** someone's notes.
- Accessibility: typed notes, optional alt text on drawings, screen-reader labels, full keyboard flow (§9).

### Later (each one is its own decision)

- **Stuck on a day or event** once the Phase 1b calendar exists: "left on Fri 12 Dec" shows on that day's view for the recipients only. It's still a message, not a reminder: it doesn't notify on that day.
- **Notes widget** when the Dashboard becomes widgets (brainstorm §3.8). The v1 dashboard section is built so it can become the widget unchanged.
- **Partner shares as recipients** once `shares` exist (Phase 1b). There's no `shares` table today.
- **Notes on boards** (brainstorm §3.5), using the same sketch component as a board tile.
- **`leave_note` for Connect Claude**, typed only and labelled "via Claude" (§11).
- Pressure-sensitive variable-width ink (pressure is stored from v1, so this needs no data change).
- Passengers via the passenger pass, if that's ever wanted.

### Never

- Done/complete, checkboxes, due dates, "remind me", recurring notes, notes to yourself, priorities. Anything here would turn notes into a to-do list.
- Chat threads, typing indicators, read receipts (Q10) or streaks. Notes are meant to be a low-pressure gesture, not a messaging app with obligations.
- Photos or uploads in notes (v1 at least). Uploads are shared groundwork that hasn't been built yet (brainstorm §5.1), and a note is meant to be a scribble.

---

## 3. The guard rail: notes are not to-dos

The worry is "Note: buy milk" → a list of those → a shared to-do list. What stops that:

| Rule | Why |
|---|---|
| Only two actions: **Keep** and **Dismiss**. The copy never says Done, Complete or Clear | Dismissing means "I've read it", not "I've done it". Nobody gets a record of what was done |
| **No due date, no send-later, no "remind me"** | A note that reappears at a time is a reminder, and reminders belong to the calendar |
| **No notes to yourself** | A note to yourself is a to-do item with nicer paper |
| **Immutable once sent** | You can't build up a list over time by editing a note |
| **Nothing aggregates** | No counts of "open notes", no overdue state, no badges that grow. A new-note dot clears as soon as you open the Dashboard |
| Kept notes are a **wall**, not a list | Grid of paper squares, newest first, no sorting/filters/ticks |

People can still write "buy milk" on a note. That's fine: it's a message, the same as a paper note on the fridge. What we never add is the *machinery* around it. Test for any future change: **if it only makes sense for a note you have to act on, it's task creep and the answer is no.** This paragraph should go into §1 next to the Shipshape carve-out when the spec section is written.

---

## 4. Who can send to whom

The code has **crews** and **crew members** today, but **no personal `shares` table** (Partner/Full read arrive with Phase 1b). So v1 eligibility is crew-based:

- **You can leave a note for anyone with an account who is aboard at least one crew with you**, and who also has the `notes` flag (otherwise the note would be invisible to them). A couple is a crew of two, so this already covers partners.
- **Checked when the note is sent, not afterwards.** If someone leaves the crew later, notes they already received stay theirs and notes they sent stay with the recipients. New notes need a shared crew again.
- **Passengers: no** (Q4). They have no account and nowhere to see a note. The passenger pass isn't built yet (§7). Revisit if it's ever wanted.
- **To yourself: no** (Q5, §3).
- **Several recipients** are allowed, up to 10 (Q6). Each recipient keeps or dismisses their own copy. Recipients see who else got it ("to you and Alex"), the same as a paper note on the fridge.
- **Partner shares later:** when shares land, a Partner who isn't a crewmate becomes eligible too. Full read and Tagged only don't: notes are for people you're close to, and Partner is the only level that implies that.
- **Not owned by a crew.** Notes are messages from a person to people, not things "we own together". They don't use the `owner` morph (user|crew). Crew membership only decides who you can send to. This is deliberate and doesn't break the "Crew is the one sharing primitive" rule: nothing is jointly owned here, so there are no per-item share lists to fear.

---

## 5. Where notes appear

1. **Dashboard, top section "Notes"**, only while the flag is on and there's something new: each new note as a paper square (about 160 px) with the sender's name and "2h ago". Tap to open full-size, then Keep / Dismiss / Reply / ♥. A "Leave a note" button sits in the section header (and in an empty state when there's nothing new: *"No messages in a bottle. Leave one?"*).
2. **`/notes`**: tabs **New · Kept · Sent**, plus "Recently dismissed" at the bottom of Kept. Sent shows who it went to and, if reactions are on, any ♥. It deliberately doesn't show seen/unseen (Q10).
3. **Composer at `/notes/new`** (full-screen sheet on phones). Recipients come first (chips: crewmates, plus "Everyone in Home"), then the paper, then Send.
4. **Sidebar**: a "Notes" item next to Shipshape, with a small dot when something's new.

Later: day/event view, widget, board tile (§2).

---

## 6. Data model

```
notes            id, sender_user_id (FK, cascade),
                 sketch (encrypted text, null),         ← canonical stroke JSON, §7.3
                 body (encrypted text, null),           ← typed words, ≤ 280 chars
                 alt_text (encrypted text, null),       ← optional description of the drawing, ≤ 200
                 paper (enum: lemon|rose|sky|mint|peach),
                 via (app|ai), created_at
                 — at least one of sketch/body; never updated after insert (no updated_at)

note_recipients  id, note_id (FK, cascade), recipient_user_id (FK, cascade),
                 seen_at (null), kept_at (null), dismissed_at (null),
                 reaction (null|'heart'), reacted_at (null)
                 unique (note_id, recipient_user_id)
                 — "delete for everyone" deletes the note row; recipients go with it

note_mutes       user_id, muted_user_id, created_at      ← primary key on the pair
                                                           a muted sender's notes are still stored but
                                                           `hidden_at` is set on arrival (see §10)
users            + note_alerts (bool, default true)
notification_outbox  + kind `note`, payload {note_recipient_id} only
```

- `note_recipients` also gets `hidden_at` (null) for mutes. That's simpler than filtering through `note_mutes` on every read, and unmuting doesn't bring old notes back by surprise.
- **Encryption:** Laravel's `encrypted` cast (`APP_KEY`), as Barometer does. We never query inside a note, so we lose nothing. It means a database dump or an admin with SQL access can't read people's love notes.
- **Size:** measured with a script that simulates a busy note (25 strokes × 80 points): about 16 KB of delta-encoded JSON, or 22 KB as absolute coordinates. Most real notes are a squiggle and a few words, so a few KB. Encryption adds about a third. Even 10,000 notes is about 200 MB at the very worst; in practice far less. A cap of 64 KB per sketch is the hard limit (§7.3).
- **Naming check:** `notes` is free in the schema. It doesn't clash with `people.notes` (a column) or `notification_outbox`.

---

## 7. Drawing: approach and dependencies

### 7.1 Input (the fiddly part on iPhone/iPad)

One small React component, `SketchPad`, reused later by boards and journals (brainstorm §5.3):

- **Pointer Events only** (not Touch Events: those are integer-rounded on WebKit, which makes strokes jittery). `setPointerCapture` on `pointerdown` so a stroke that runs off the edge still ends cleanly.
- **`touch-action: none` on the drawing surface only**, plus `user-select: none` and `-webkit-touch-callout: none`. This stops scroll, pinch-zoom, double-tap zoom and the iOS magnifier while drawing. The rest of the page still scrolls. On phones the composer is a fixed full-screen sheet, so pull-to-refresh can't trigger.
- **`getCoalescedEvents()` where available** (feature-detected). It gives the in-between pen samples, so fast strokes stay smooth on 120 Hz screens and with Pencil. Without it we just use the plain events.
- **Palm rejection heuristic** (tldraw does the same): once a `pen` pointer has been seen in this composer, ignore `touch` pointers until the composer is closed. Also ignore any non-primary pointer, so a second finger never draws. The web has no real palm-rejection API, and iPadOS doesn't let finger touches through while the Pencil is down anyway, so this covers the common case. A "finger draws" toggle isn't needed.
- **Pressure:** stored (0–100) when `pointerType === 'pen'` and pressure > 0. Mouse/finger strokes store none. v1 renders a constant width per stroke anyway (§7.2).
- **Known iPadOS quirk:** Scribble (handwriting-to-text) has eaten pointer events in some iPadOS versions. Our surface isn't a text field, so it shouldn't trigger, but it goes on the real-device test checklist (§14).
- **Coordinates** are normalised to a fixed 1000 × 1000 grid (the note is square), so a note drawn on an iPad renders identically on a phone.

### 7.2 Smoothing: our own, not perfect-freehand

| | perfect-freehand | Our own |
|---|---|---|
| What it gives | Pressure-sensitive, variable-width, "real pen" outlines; the stroke is filled as a polygon | Constant-width strokes, smoothed with midpoint quadratic curves plus a little streamlining (each point eased towards the last) |
| Size / deps | Small (a few KB), zero dependencies | ~60 lines in `resources/js/lib/sketch.ts` |
| Licence | MIT (AGPL-compatible) | Ours |
| Maintenance | Mature but quiet: last release about 2024 (1.2.x). Arguably "finished" rather than abandoned | Ours to maintain, but it's trivial |
| Look | Lovely, ink-like | Tidy felt-tip/marker look. Very "post-it" |

**Recommendation: write our own for v1** (Q11). CLAUDE.md says to keep the dependency list short and not to add a library for what a few lines of our own code cover. A marker look suits a post-it, and constant width renders as a plain SVG `<path stroke=…>`, which is the simplest possible renderer. Because pressure is stored from day one, adding perfect-freehand later is a rendering change only: no stored note changes.

### 7.3 Storage format and server validation

```json
{ "v": 1, "strokes": [ { "ink": "blue", "size": "m", "pts": [512, 300, 40, 3, -2, 42, 4, -1, 45] } ] }
```

- `pts` is a flat list of `x, y, pressure` triples, **delta-encoded** after the first point (smaller and gzips well). Pressure is omitted (two numbers per point) when the stroke has none: `"p": false`.
- `ink` and `size` are **enum keys**, not hex colours or numbers, so a note can't carry arbitrary CSS and the theme decides what "blue" looks like in dark mode.
- **The server never stores the client's bytes as sent.** A PHP `Sketch` value class decodes, validates and re-serialises it canonically:
  - `v` must be 1. Arrays only, integers only (no floats, strings, NaN or nested junk).
  - After decoding the deltas, every point is within 0–1000 and every pressure within 0–100.
  - Caps: **≤ 150 strokes, ≤ 6,000 points in total, ≤ 64 KB of raw JSON**. Drawings that go over are refused with a friendly "That's a lot of ink. Try a smaller note." The composer stops accepting strokes before it hits the cap, so in practice nobody sees the error.
  - Single-point strokes become a dot. Empty strokes are dropped. A sketch with no strokes left counts as no sketch.
  - Either `sketch` or `body` has to be present.
- **Rendering is XSS-safe and CSP-friendly by construction:** React renders `<svg viewBox="0 0 1000 1000">` containing `<path d={…}>` elements whose `d` is built from integers in our own code, and `stroke` comes from a fixed token map. No `innerHTML`, no `dangerouslySetInnerHTML`, no SVG markup ever stored or served, no `blob:`/`data:` images. This fits the current CSP (`img-src 'self' data:`, `style-src` already allows inline style attributes) and still holds once the CSP is enforced.
- **No thumbnails or server-side rendering.** SVG scales, so the dashboard square and the full-size view are the same element at different sizes. Emails carry no image (§10), so the server never needs to render a note. That matters on 20i: no Node, no Imagick work in cron.

**Why not PNG or stored SVG:** a PNG is 30–80 KB at 2×, blurry when scaled up, needs an upload pipeline, and can't change its ink colour for dark mode. Stored SVG markup is an XSS surface that would need a sanitiser. Strokes avoid both.

### 7.4 The prototype

Not built for this plan. The size figures in §6 come from a scratch script; the input notes come from the research (sources at the end). If you want to feel the smoothing before approving, a throwaway single-file prototype for a real iPad is about an hour's work. That's optional.

---

## 8. Typed notes, paper and ink

- **Typed:** up to 280 characters. It goes on the paper in a handwriting-style font from a short bundled list (or the UI font if we'd rather not add one; Q12), and can sit under a drawing ("🐟 fed the cat") or alone.
- **Paper:** five colours: lemon, rose, sky, mint, peach. Each is a theme token with a light and a dark-mode version, so a note never glares at night.
- **Ink:** four colours: charcoal, blue, red, green, each checked for WCAG AA contrast against every paper in both modes. Plus **three pen sizes**.
- **Tools:** undo last stroke, clear (with its own undo). **No eraser in v1**: undo covers squiggles, and a stroke-splitting eraser adds code for little gain on a 2-inch note.
- **Fun bits that cost almost nothing:** a slight random tilt (±2°) per note on the wall, a soft drop shadow, a "peel" animation on dismiss that respects `prefers-reduced-motion`. Empty-state and toast copy in the house voice (*"Bottle's away!"*).

---

## 9. Accessibility

Drawings are inaccessible by nature, so the plan is to give every way in a fallback rather than pretend otherwise (§22 baseline):

- **Typed notes are first-class.** The composer opens on the paper with both "Draw" and "Type" available. Keyboard and screen-reader users can send a perfectly good note without drawing.
- **Optional alt text** on drawings: "Describe your drawing (optional)" under the canvas, shown after the first stroke. It isn't required, because forcing it would kill the spontaneity. Copy nudges gently: *"Helps if Sam uses a screen reader."*
- **Announcements:** each note renders as `role="img"` with an accessible name like *"Note from Sam, 2 hours ago: a drawing — 'cat asleep on the sofa'. Text: fed the cat."* With no alt text it says *"a drawing with no description"* rather than staying silent. New notes on the Dashboard are in a labelled section, read in order, with Keep/Dismiss/Reply as real buttons.
- **Keyboard:** every composer control (recipients, paper, ink, size, undo, clear, type, send) is reachable and labelled. The drawing surface is skipped in tab order when you're typing. Focus returns to a sensible place after Dismiss, so it isn't lost.
- **Colour:** paper/ink pairs are contrast-checked, and paper colour never carries meaning.
- **Motion:** tilt and peel animations go away under `prefers-reduced-motion`.
- axe-core checks on `/notes` and the composer in Playwright (§14).

---

## 10. Notifications

- **The code already has web push.** `PushSender` and `user_devices` are in, and Barometer check-ins already push with email as a fallback. SPEC §14 still calls iOS push "Phase 1.5", but the plumbing exists, so notes can push from day one. Users need the PWA on their Home Screen to get push on iOS. Without it they just see the note next time they open the app.
- **Queueing:** sending a note writes one `notification_outbox` row per recipient, `kind = note`, payload `{note_recipient_id}` only, `send_at = now`. A `NoteDrainer` runs inside `reminders:drain` (every minute, no daemons). At send time it re-checks that the note still exists, hasn't been dismissed or hidden, the recipient still has the flag and `note_alerts` is on, and the sender isn't muted. It gives up after an hour: a late "you've got a note" is pointless, because the note is already on their Dashboard.
- **Words:** title **"Offing"**, body **"Sam left you a note."** The sender's first name but nothing from the note itself (Q14). Lock screens are seen by other people, as Barometer already recognises. Tapping opens `/notes`.
- **Coalescing:** if more notes from the same sender arrive while one is still pending, or within 10 minutes of the last push, they fold into one: "Sam left you 3 notes." Nobody gets buzzed ten times by a doodling partner.
- **No email per note** (Q15). Email for every scribble would be noise, and an inbox is a worse place for a love note than the app. If someone has no push device, they find the note on the Dashboard. Later, a line in the weekly digest ("2 notes waiting") is an option.
- **Off switch:** "Note alerts" in Settings → Notifications (on by default). Switching it is audited, the same pattern as Barometer check-ins.
- **Admin outbox** shows these rows as "Note" with no sender, recipient or content beyond the user id it's for.

---

## 11. Privacy, safety, audit and retention

### Who can see what

- **The sender and the recipients only.** A note isn't visible to anyone else in the crew (unless they're a recipient), to Partners, in ICS feeds, in free/busy, in crew pages, or in `get_briefing`/`find`.
- **Admins** can't see note content anywhere in the app. The database holds it encrypted.
- **Routes** look notes up through the viewer's own `note_recipients` row (or `sender_user_id` for Sent). Any other id is a 404, never a 403, so ids can't be probed.

### Unwanted notes inside a crew

Households aren't always happy places, so the controls favour the recipient and stay quiet:

- **Mute** (from a note's menu or `/notes` settings): "Stop showing notes from Sam." New notes from Sam are stored with `hidden_at` set, never notify, and never show. **Sam isn't told** and sees nothing different (Q17), so muting never escalates anything. **Unmute** shows only new notes from then on. Hidden notes are purged after 30 days.
- **Dismiss**/**delete** any received note at any time. A recipient deleting their copy doesn't affect the sender's or other recipients' copies.
- **Leaving the crew** stops new notes completely (the crew-based eligibility in §4).
- **Rate limits:** 30 notes a day per sender, and 10 an hour to the same recipient. Generous for affection, and a limit on floods.
- **No report-to-admin flow** at dogfood scale. Admins can't read notes, and households are friends and family. Revisit before public signup, along with the rest of the public-launch privacy work (§22).

### Audit (`AuditLog::record()`, never content)

| Action | Meta |
|---|---|
| `note.sent` | recipient user ids, `has_sketch`, `has_body`, `via` |
| `note.deleted_for_everyone` | recipient count |
| `note.muted` / `note.unmuted` | the other user's id |
| `notes.alerts.enabled` / `.disabled` | — |
| `note.leave` via Connect Claude (later) | the usual `connect_claude.tool` row |

Keep, dismiss, react and seen are **not** audited. They're everyday use rather than auth/share/token events, and logging them would build exactly the activity trail we don't want. This is the same reasoning as Shipshape ticks.

### Retention and deletion

- **Kept and new notes** stay until someone deletes them.
- **Dismissed notes** are restorable for 30 days, then the recipient row is purged by the scheduler. When a note has no recipient rows left *and* the sender has removed it from Sent, the note row itself goes.
- **Hidden (muted) notes** are purged after 30 days.
- **The sender deleting their account deletes their notes for everyone** (Q19). Handwriting is the sender's personal data and they've left. Recipients aren't warned in advance, but the full data export (§23 Phase 1b) includes your **received** notes as SVG files, so anyone can keep a copy of a note they love before that happens. Export renders the SVG from strokes in PHP with integer-only paths, the same escaping-free approach as in the browser.
- **The recipient deleting their account** removes their `note_recipients` rows (FK cascade). The sender's Sent view shows "a former crewmate".
- Hooked into `User::deleting` alongside the existing cascade (people, crew handover, Connect Claude).

---

## 12. Connect Claude (MCP)

- **v1: nothing.** The value of a note is that a person made it.
- **Later (Q20): `leave_note`.** Typed only, write-new access level, `destructiveHint` (it reaches a real person, like `save_event`'s tags). The result says who got it ("Left Sam a note"). The note carries a visible **"via Claude"** label (`via = ai`) so nobody mistakes it for something their partner wrote by hand. Same eligibility, rate limits and audit as the app.
- **Reading notes: never.** Notes are other people's private messages to you. Sending them to a third party is exactly the "other people's data" problem §12 worries about. `get_briefing` doesn't even mention a count. If wanted later, "you have 2 new notes" (no names, no content) is the most it should say.

---

## 13. Flag, naming and rollout

- **Flag:** `App\Features\Notes`, `$name = 'notes'`, `$description = 'Handwritten post-it notes for crewmates: draw or type, keep or dismiss.'`, `$stage = Rollout::Admins`, added to `Features::classes()`.
- **Both ends need it:** the recipient picker lists only crewmates with the flag, and a note's routes 404 for anyone without it. Admin promotes on `/admin/features`: Admins → Beta (household dogfood) → Everyone.
- **Name (Q1):** "Notes" in the UI and copy (nav, buttons, flag): plain, like Shipshape copy says "chores". "Message in a bottle" lives in the empty state, the guide page title and toasts, where whimsy helps and nobody has to guess what it is. A sidebar item called "Bottles" would need explaining.
- **When (Q2):** the brainstorm put this third in the v2 order, after the widget dashboard and trips. But it **doesn't depend on any of that groundwork**: no uploads, no unfurler, no widgets. It can ship as a plain dashboard section now and become a widget later at no extra cost. It's small, very visible and builds the sketch component early. Recommendation: build it next after whatever's in flight, rather than waiting for v2.

---

## 14. Build order (PR-sized, each dark behind `notes`)

1. **Spec + flag.** SPEC §27 written from the answered version of this plan; the guard rail added to §1; the `Notes` StagedFeature; docs index updated. No behaviour.
2. **Sketch core.** `resources/js/lib/sketch.ts` (encode/decode deltas, smoothing, `d` builder), `SketchPad` (input) and `SketchView` (render) components, and the PHP `App\Support\Sketch\Sketch` validator/canonicaliser with unit tests. Admin-only preview page so the iPad can be tried on staging before any notes exist.
3. **Notes: send and receive.** Migrations (`notes`, `note_recipients`, `note_mutes`, `users.note_alerts`), models, eligibility service, composer (`/notes/new`), `/notes` (New/Kept/Sent), keep/dismiss/undo, reply, delete-for-everyone, Dashboard section, sidebar item, rate limits, audit rows.
4. **Notifications.** Outbox kind `note`, `NoteDrainer` in `reminders:drain`, coalescing, Settings toggle, admin outbox label.
5. **Safety and lifecycle.** Mute/unmute, hidden notes, retention purge in the scheduler, account-deletion cascade, received notes in export.
6. **Polish.** ♥ reaction (if approved), paper tilt/peel animation, typed font, guide page (`docs/guide/Notes.md`), accessibility pass with axe-core, real-device checklist on staging.

Later PRs: day/event stickers (after Phase 1b), widget (after the widget dashboard), Partner shares as recipients, `leave_note` MCP tool, variable-width ink.

---

## 15. Test plan

**Pest (feature + unit)**

- `Sketch` validator: accepts a good sketch; refuses floats, strings, nulls, NaN, nested arrays, wrong `v`, out-of-range points after delta-decoding, unknown ink/size keys, too many strokes/points/bytes; drops empty strokes; canonical output is stable (decode → encode → same bytes).
- Eligibility: can send to a crewmate with the flag; can't send to someone with no shared crew, a passenger, someone without the flag, yourself, or more than 10 people; "Everyone in Home" expands to the right people and excludes you.
- Access: a recipient sees their copy, the sender sees Sent, everyone else gets a 404 (including another crewmate, an admin, and a guessed id); flag off → 404 for the whole section.
- Lifecycle: keep, dismiss, undo, restore within 30 days, purge after; delete-for-everyone removes it for all; mute hides and suppresses push, unmute shows only later notes; account deletion as sender and as recipient.
- Guard rail: there's no route or column for done/due/send-later (a schema-level test that the `notes` table has no date columns beyond `created_at` is cheap and makes the rule visible).
- Notifications: one outbox row per recipient with the payload holding only the id; the drainer skips dismissed, hidden, deleted, muted and alerts-off cases and gives up after an hour; coalescing yields "Sam left you 3 notes." **Render the push payload for real** and assert it contains no note text. CLAUDE.md records a bug that `Mail::fake()` missed, so don't rely on fakes alone.
- Audit: rows exist for the actions in §11 and contain no `body`, `sketch` or `alt_text`.
- Rate limits hit at 30/day and 10/hour.
- Encryption: the raw DB column isn't plaintext.

**Frontend**

- `npx tsc --noEmit`, `npm run build`.
- Playwright: draw with the mouse and send; emulate iPhone and iPad (touch), and dispatch `pointerType: 'pen'` events to check palm rejection (touch ignored after pen). Keyboard-only typed note from composer to recipient's Dashboard. Screen-reader name on a received note. axe-core on `/notes`, the composer and the Dashboard.
- Boot the app and do the whole flow with two accounts (CLAUDE.md: exercise the real flow, not just tests).

**Real devices on staging (manual checklist, can't be automated)**

- iPhone Safari and Home Screen PWA: finger drawing doesn't scroll the page, no magnifier, no zoom, no pull-to-refresh.
- iPad + Apple Pencil: smooth fast strokes; palm resting on the screen doesn't draw; Scribble on/off makes no difference.
- Push arrives on a Home Screen iPhone with the right words, and tapping opens the note.
- Dark mode papers and inks look right.

---

## 16. Risks

| Risk | Mitigation |
|---|---|
| **Task creep** ("can I tick a note off?") | The guard rail in §3, written into §1, plus the schema test in §15 |
| **iOS Safari input quirks** (Scribble, missing coalesced events, Pencil/finger exclusivity, changes in new iPadOS versions) | Feature detection, the pen-then-ignore-touch heuristic, an admin preview page in PR 2 to test on real devices before notes exist, and the real-device checklist |
| **Unwanted notes or coercion in a household** | Quiet mute, rate limits, leaving the crew stops everything, no read receipts, admins blind to content |
| **Notification noise** | Coalescing, no email, per-user off switch |
| **Intimate content in a DB dump or backup** | Encrypted at rest. Off-host backups are already encrypted (§22) |
| **Our own smoothing looks worse than expected** | Pressure is stored, so switching to perfect-freehand (MIT, small) is a render-only change |
| **Push copy names the sender on a lock screen** | Content-free; Q14 offers a no-name variant |
| **Recipients lose a cherished note when the sender deletes their account** | Received notes are in the data export as SVG; Q19 offers the alternative |
| **Storage growth** | 64 KB cap per sketch, retention purge, measured sizes are small |

---

## 17. Questions for the owner

Reply "yes to all except …" and say what you'd change. Each has my recommended answer.

1. **Name.** "Notes" in the UI and nav; "Message in a bottle" only in the empty state, guide page and toasts. Flag `notes`. → **Yes.**
2. **When.** Build it next after what's in flight, as a dashboard section, rather than waiting for its v2 slot (it needs none of the v2 groundwork). → **Yes.**
3. **Recipients.** Anyone with an account in a crew with you (and the flag). Add Partner shares when shares exist; never Full read/Tagged only. → **Yes.**
4. **Passengers.** No notes to passengers. → **Yes (no).**
5. **Notes to yourself.** Not allowed: that's a to-do. → **Yes (not allowed).**
6. **Several recipients.** Up to 10, with an "Everyone in <crew>" shortcut that expands at send time; recipients see who else got it. → **Yes.**
7. **Guard rail.** Keep and dismiss only; no done, tick, due date, send-later or recurring; immutable once sent; written into §1. → **Yes.**
8. **Delete for everyone.** The sender can delete a note for everyone at any time. → **Yes.**
9. **Reactions.** One optional ♥ the sender sees. No reply threads (reply = new note). → **Yes.**
10. **Read receipts.** None: the sender never sees whether it's been seen. → **Yes (none).**
11. **Drawing library.** Our own ~60-line smoothing, constant-width "marker" strokes, no perfect-freehand in v1; store pressure so we can switch later. → **Yes.**
12. **Typed notes.** Allowed, up to 280 characters, alone or under a drawing. Shown in the UI font, not a bundled handwriting font (one less asset). → **Yes.**
13. **Paper and tools.** 5 paper colours, 4 inks, 3 sizes, undo + clear, no eraser in v1; optional alt text on drawings. → **Yes.**
14. **Push words.** Title "Offing", body "Sam left you a note." (sender's first name, no content); coalesced; off switch in Settings. Alternative: "You've got a note." with no name. → **Yes (with the name).**
15. **Email.** No email per note; maybe a line in the weekly digest later. → **Yes (no email).**
16. **Encryption.** Sketch, text and alt text encrypted at rest with the `encrypted` cast. → **Yes.**
17. **Mute.** Quiet mute: the sender isn't told and notices nothing; no admin report flow until public launch. → **Yes.**
18. **Retention.** Dismissed and hidden notes purged after 30 days; kept and new notes stay until deleted. → **Yes.**
19. **Sender deletes their account.** Their notes are deleted for everyone; received notes are in everyone's data export as SVG beforehand. Alternative: recipients keep them, attributed to "a former crewmate". → **Yes (delete for everyone).**
20. **Connect Claude.** Nothing in v1. Later a typed-only `leave_note` with a visible "via Claude" label. Claude never reads notes, and the briefing doesn't mention them. → **Yes.**
21. **Stuck on a day/event.** Not in v1. Add after the Phase 1b calendar, as a sticker on that day for recipients only, never a reminder. → **Yes.**

---

## Sources

- [MDN — Using Pointer Events](https://developer.mozilla.org/en-US/docs/Web/API/Pointer_events/Using_Pointer_Events) (`touch-action: none` for drawing surfaces)
- [tldraw — "A touchy subject"](https://tldraw.dev/blog/a-touchy-subject) (pen vs touch handling on iPad)
- [Reading Apple Pencil pressure in the browser: getCoalescedEvents](https://dev.to/sendotltd/reading-apple-pencil-pressure-in-the-browser-pointerevent-getcoalescedevents-and-the-2e23)
- [WebKit bug 133180](https://bugs.webkit.org/show_bug.cgi?id=133180) (Touch Events' integer coordinates → use Pointer Events)
- Apple Developer Forums: [Pencil + palm interrupting finger input](https://developer.apple.com/forums/thread/847321), [Pencil blocking finger touches](https://developer.apple.com/forums/thread/89773), [iPadOS 14 Scribble eating PointerEvents](https://developer.apple.com/forums/thread/662874), [PointerEvents with Apple Pencil Pro](https://developer.apple.com/forums/thread/776468)
- [Apryse community — palm rejection in JS on iOS](https://community.apryse.com/t/enable-better-support-for-apple-pencil/4071)
- perfect-freehand: [jsDelivr](https://www.jsdelivr.com/package/npm/perfect-freehand), [Socket](https://socket.dev/npm/package/perfect-freehand), [Snyk advisor](https://dev.snyk.io/advisor/npm-package/perfect-freehand) (MIT; last releases 1.2.x, about 2024)
- Couples/drawing widget apps and their reviews: [noteit](https://apps.apple.com/gb/app/id1570369625), [Loveit](https://apps.apple.com/us/app/id1609366842), [Noteit Drawing Widget – MeMO](https://apps.apple.com/au/app/id1614989962), [duonota](https://apps.apple.com/us/app/id6755640621), [Bondly](https://apps.apple.com/us/app/-/id6754379190). Common praise: fun, intimate, quick. Common complaints: drawing tools vanishing mid-stroke, drawings lost after updates, widgets not refreshing, ads and paywalled "read receipts"/history. Lessons for us: never lose a note (save on send, not on a timer), keep the composer simple and stable, and no ads ever (principle 8).

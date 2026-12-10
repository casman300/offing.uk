# Brainstorm — boards, wish lists, notes, journals, trips & customisation

*Brainstorm, 9 December 2026. **Nothing here is approved.** It records the ideas, checks them against [SPEC](../SPEC.md), and suggests a v2 order (after the Phase 1b calendar MVP). Anything that goes ahead gets its own SPEC section and decision first, the way Shipshape (§25) and Barometer (§26) did.*

---

## 1. The ideas, as raised

1. **Co-op goals** — goals you work towards together.
2. **Shared vision boards** (and mood boards) — pinned images, links and notes, made together.
3. **Wish lists that aren't just Amazon** — one place for all your wish lists; any link, from any shop. Ideally it fetches a picture and price automatically, but a working link is enough. **Amazon wish list import** would be nice.
4. **Project lists linked to boards** — e.g. decorating: a furniture wish list per room, shown *on* that room's vision board, so the living-room board and living-room list sit together without hopping between screens.
5. **Handwritten post-it notes** — draw a squiggle or scribble a note and leave it for someone in the app, instead of a paper note on the side.
6. **Paperless bullet journal** — habit, mood, weather and reading trackers, customisable with stickers and colours. A personal dashboard where you pick which trackers you share and which you keep to yourself.
7. **Shared to-do lists and chore lists.**
8. **Shared holiday itinerary** — flights, hotel, excursions, useful numbers, travel insurance documents, all in one place so everyone on the trip has them.
9. **Customisable home dashboard** *(added later in the session)* — swap widgets in and out, and choose what the home screen shows by default: the calendar, the planner/journal, chores…
10. **Themes** — a set of built-in themes plus a way to make your own; shareable later.
11. **Make your own widgets** — not sure how yet, but it would be cool.

All of these are collaborative: whoever's involved can see and edit.

---

## 2. Against the spec

Status key: ✅ fits and extends something already planned · 🟡 fits, needs a decision · 🔴 conflicts with a hard rule.

| Idea | Status | Closest existing thing | Notes |
|---|---|---|---|
| Holiday itinerary | ✅ | **Trips** (§23 backlog), email-to-event (Phase 3) | The best fit of the lot — see §3.1 |
| Wish lists | ✅/🟡 | **Gift memory** (`gift_links`, §23 stretch), **gift claiming** (backlog) | Already half-planned; one wording question against "generic lists" — §3.2 |
| Habit tracker | ✅ | Shipshape's schedule + log engine (§25) | Habits repeat, so they pass the §1 test by definition |
| Weather tracker | ✅ | Weather on events (backlog), sunrise/moon layer (backlog) | Can fill itself in — no typing |
| Reading tracker | ✅ | Diary layers (Phase 3) | "Books" is just another diary layer |
| Post-it notes | 🟡 | Nothing yet | New, small, delightful; one guard rail needed — §3.4 |
| Vision / mood boards | 🟡 | Nothing yet | New concept; needs image uploads — §3.5 |
| Room projects (board + list) | 🟡 | Shipshape areas (Kitchen, Bathroom…) | Depends on boards and wish lists both existing |
| Mood tracker | 🟡 | **Barometer** (§26) | Health data — §3.3 |
| Bullet journal shell + stickers | 🟡 | Colour schemes (§3.7), "diary/journal" words reserved (§26 naming) | This could *be* the general section §26 kept those words free for |
| Co-op goals | 🟡 | Nothing yet | Easy to turn into a task list — §3.6 |
| Chore lists | ✅ | **Shipshape** (§25) — already built | Nothing new to do |
| Shared to-do lists | 🔴 | — | Permanent non-goal (§1). See §4 |
| Customisable dashboard | ✅ | Dashboard "In the offing" (§25), kitchen display `/today` (backlog) | The dashboard already shows a section per feature — §3.8 |
| Built-in themes | ✅ | Colour scheme setting (principle 7) | The UI already runs on swappable colour variables — §3.9 |
| Your own themes, shared | 🟡 | — | Needs a contrast check before saving or sharing — §3.9 |
| Your own widgets | 🟡 | Connect Claude (§12) | Possible as "build from blocks"; never user-written code — §3.10 |

### Fits the sharing model as-is

Every idea that's shared lands on the existing rule (§7): **things are owned by a user or a crew**. A board, wish list, trip or tracker owned by you is private; owned by the household crew, everyone aboard sees it; "who can edit: all crew / captains only" is the one switch. No per-item share lists. A couple is a crew of two, so "share this with my partner" is "move it to our crew" — same as chore lists today.

### Where it doesn't quite

"Pick which trackers I share" on a personal journal, *without* making them jointly owned, is a different shape: it's "how much of *my* stuff can you see", which is what personal **shares** (Partner / Full read / Tagged only) answer for the calendar. Two options for later:

- **(a)** Trackers you want others to see go in a crew; everything else stays private. Simple, no new concept, but a "my reading this year" tracker isn't really jointly owned.
- **(b)** Each tracker gets a "show to people I share my calendar with" tick, reusing existing shares. Partner's "see everything" would **not** include health-type trackers (mood), same as Barometer.

Leaning (b), decided when journals are specced.

---

## 3. Notes per idea

### 3.1 Trips & itinerary ✅

Already in the backlog as "Trips — container events holding sub-events". The brainstorm adds what goes *inside* a trip:

- **Bookings**: flights (number, times, terminal, seat), hotel (address, check-in, reference), car hire, excursions — each one also an event on the calendar, in the right timezone (§10).
- **Useful numbers & info**: insurance helpline, hotel phone, policy number, emergency contacts.
- **Documents**: insurance PDF, booking confirmations, tickets.
- Owned by a user or a crew → everyone on the trip sees the same thing.
- **Works offline** (PWA cache) — the airport and the abroad-with-no-data moments are exactly when you need it.
- Later: forward a booking email and it fills itself in (email-to-event, Phase 3).

Things to decide: **file uploads** don't exist yet (see §5); documents like insurance policies are sensitive, so encrypted at rest, never in ICS feeds, and out of AI connections unless switched on. Passport numbers shouldn't be stored at all. A **packing list** will be asked for next — it's a one-off checklist, so it hits the same §1 line as to-dos (§4).

### 3.2 Wish lists ✅/🟡

Close to the "Gift memory" stretch goal, which already has `gift_links` per person. The brainstorm widens it: **your own** wish lists, more than one, any link.

- **An item** = link (required) + title, and optionally picture, price, notes, "really want this" star. A link alone is a valid item.
- **Auto-fill** picture and price from the page's Open Graph / product metadata, best effort. Fetching other sites from our server needs guarding (block internal addresses, small timeouts, size limits) — it's a classic SSRF hole otherwise. Some shops block bots; then it's just a link, which is fine.
- **Gift claiming** (already in the backlog) is what makes it shared: friends can mark "I've got this" and **the wisher never sees who claimed what**, or the surprise is gone.
- **Amazon import**: Amazon has no public wish-list API, so this means reading a public list page — fragile and against their terms. Better shape: paste the list URL, we fetch what's visible once, and you tidy up. Research before committing; it may not survive.
- **Affiliate links** are allowed (principle 8) only if clearly labelled — never silently rewrite someone's link.
- **The wording question**: §1 says generic shared lists aren't approved. A wish list is *specific* (things you'd like, with links, for gifting or saving up), not a general-purpose list. Worth writing that boundary into the spec when it's approved, so it doesn't become "a list of anything" — which would be a to-do list by another name.

### 3.3 Bullet journal & trackers 🟡

- **Habit tracker** — "drink water", "walk 10k steps", "read 20 minutes": repeats, gets ticked, has streaks. Mechanically very close to a floating Shipshape chore and its log. Keep habits **personal** and chores **household**; share the engine, not the screen.
- **Weather tracker** — fill it in automatically from your home location (Open-Meteo is free, no key). Zero effort, nice on the year view.
- **Reading tracker** — books started/finished, maybe pages; a diary layer like Spotify/fitness.
- **Mood tracker** — mood is health data (UK GDPR special category). Barometer (§26) is the precedent: owner-only by default, never in feeds or notifications, AI only with its own switch. A simple daily mood pixel is a *different* thing from Barometer's CBT log — keep them separate, but give the mood tracker the same privacy rules. Sharing mood with a partner should be possible but opt-in per tracker.
- **Customisation** — stickers, colours, layouts. Fits principles 6 and 7 (fun tone, colour scheme as a setting). Stickers can be a bundled pack (SVG, in the repo) — no user-uploaded sticker marketplace.
- **The year/month spread** ("year in pixels") is the classic bullet-journal page and doubles as a calendar layer — ties journals back to the core product rather than bolting on a separate app.
- **Naming**: "Logbook" is tempting but Shipshape already has "the ship's log". §26 deliberately kept "diary" and "journal" free for a general section — this is a candidate for it.

### 3.4 Post-it notes 🟡

Draw or scribble on a small canvas, stick it for someone.

- Store the drawing as vector strokes (tiny JSON), not an image — cheap, crisp at any size, no upload pipeline needed.
- Where it shows: the recipient's dashboard ("In the offing"), optionally stuck on a day, event or board. Push notification once iOS push lands (Phase 1.5).
- To someone with an account in a shared crew (or a partner). No notes to passengers, at least at first.
- **Guard rail**: a note is a message, not a reminder. It can be **kept or dismissed** — no "done" state, no due date. The moment it gets a tick box it's a to-do list.
- Name suggestion that fits the family: **"Message in a bottle"** (or simply "Notes").
- Fuller draft plan, with questions for the owner: [Plan — handwritten post-it notes](Plan-post-it-notes.md) (not approved).

### 3.5 Vision & mood boards 🟡

- A board = a canvas of tiles: image, link (with fetched preview, same unfurler as wish lists), text, colour swatch, sketch note.
- Owned by a user or crew, like everything else.
- Needs **image uploads** — first real use of file storage (§5).
- Free-form drag-and-drop canvas vs. a simple masonry grid: grid first (far less code, works on phones), free canvas later if missed. Keep the dependency list short (CLAUDE.md).

### 3.6 Co-op goals 🟡

The risk: "Goal: redecorate the living room" → sub-steps → that's a project plan. Shape that stays on the right side of §1:

- A goal is a **target you count towards**, not a list of steps: "save £3,000 for Japan", "50 walks together this year", "read 12 books each".
- Progress comes from logging (amounts, ticks) or from trackers/habits that feed it.
- **No subtasks, ever.** If a goal needs steps, it's a project, and projects are out.

### 3.7 Room projects (board + wish list together) 🟡

Rather than a third concept, let a **board embed a wish list as a tile**: the living-room board shows the living-room list inline, editable in place. Room names can reuse Shipshape's area suggestions (Kitchen, Living room…). No new "project" table: the board is the container.

Keep this separate from `places` (§23 backlog, travel geography) and `addresses` (postal) — a room on a board is neither.

### 3.8 Customisable home dashboard ✅

The Dashboard ("In the offing", §25) already shows a section per feature you have switched on — chores, birthdays, Barometer readings, and events once the calendar lands. Turning those sections into **widgets** is a natural next step:

- **Widgets**: today's agenda, month calendar, chores due, upcoming birthdays, habit streaks, weather, a post-it note wall, a trip countdown, a wish-list preview, a board.
- **Add, remove, reorder and resize** from an "Edit dashboard" mode. Phones get one column in the same order, so there's one layout to look after, not one per screen size.
- **Choose your home screen**: land on the dashboard, the calendar, the journal or Shipshape. This is one setting.
- **Stored on the profile, with a per-device override** — the same pattern principle 7 already sets for the colour scheme. The kitchen tablet (`/today`, backlog) can be just another saved layout: big agenda + chores + weather.
- A widget appears only when its feature flag is on for you, as the dashboard sections do today.
- Crew dashboards (a shared household screen) are a later question. Start with personal ones.
- **"Tasks" as a widget** means Shipshape chores. There's still no to-do list to show (§4).
- Accessibility (§22): every widget needs a sensible keyboard and screen-reader order. A fixed grid helps here more than free placement does.

### 3.9 Themes ✅ / 🟡

- **Already half there.** The app's look comes from a small set of colour variables (shadcn: background, foreground, primary, accent, muted…). A theme is a named set of those values, with a light and a dark version — **data, not code**.
- **Built-in themes** ship in the repo. Nautical ones fit the brand: Harbour (default), Sunset at sea, Deep water, Sea glass, Lighthouse (high contrast). Changing a theme is a PR.
- **Make your own**: pick a few colours, and work out the rest of the palette automatically (text colours, borders, hover states). Optionally add a font from a short bundled list and a corner-roundness slider. **Every theme is contrast-checked** (WCAG AA) before it can be saved, so a custom theme can't make the app unreadable (§22 accessibility baseline).
- **Safe to share**: store only validated colour values, never raw CSS. Free-form CSS would allow injection and break the Content Security Policy (#56). Sharing is then just copying a small record: a share link, or later a gallery. Crews could have a crew theme.
- **Gap to fix along the way**: light/dark is only kept in the browser's local storage today (`use-appearance.tsx`), not on the profile as principle 7 says. Themes should land in the profile + per-device setting from the start.
- Journal stickers and colours (§3.3) can use the same theme values, so a page matches the rest of the app.

### 3.10 Make your own widgets 🟡

There are three possible shapes. Only the first two are safe:

1. **Build from blocks** (recommended): a widget is a saved configuration — *a source* (a calendar, a chore list, a tracker, a crew, a trip) + *a view* (list, count, streak, progress bar, mini-calendar, countdown) + *a filter and a title*. "Days until Japan", "Sam's chores this week" and "Books read this year" are all just configs. No code, nothing to review, and shareable the same way themes are.
2. **Ask Claude to make one**: through Connect Claude (§12), "make me a widget that shows…" writes one of those block configs. This is the cool version of "I'm not sure how" without new risk: Claude builds the config, and the app renders it.
3. **User-written code** (HTML/JS widgets): **no.** It means running other people's code inside a page that holds your calendar, people and health data. One shared widget could steal everything. Even sandboxed iframes would bring a review and moderation burden we don't want.

Shared widgets can show only what the *viewer* is allowed to see. A widget config holds no data, just what to show, so sharing "Sam's chores" with someone outside the crew shows them nothing.

---

## 4. The conflict: shared to-do lists 🔴

Tasks/to-dos are a **permanent non-goal** (§1, CLAUDE.md hard rules) — "calendar apps die of task creep". The brainstorm asks for them, so the honest answer is no, with alternatives:

- **Chore lists** are already built — Shipshape. Anything that *repeats* goes there.
- **One-offs** ("book the plumber", "buy wrapping paper") stay in Reminders/Todoist. If Apple Reminders shared lists are what the household uses, a later "show my Reminders due today on the dashboard" import could be considered — that's a read-only view, not a task system.
- **Packing lists and goal sub-steps** will keep pulling the same way. Same test applies: if it only makes sense once, it's a task.

If you want to revisit the non-goal itself, that's a deliberate spec change, not something to slip in via wish lists or itineraries.

---

## 5. Shared groundwork these ideas need

Several ideas lean on the same missing pieces. Building them once, early in v2, makes the rest cheaper:

1. **File & image uploads** — boards, trip documents, maybe journal photos. Private storage outside `public/`, served through signed, expiring URLs, size limits, image resizing in PHP (no Node on the host). Watch 20i disk quota and the off-host backup size (§22). Account deletion has to delete files too.
2. **Link unfurler** — fetch title/image/price from a URL, SSRF-guarded, cached, run on the scheduler queue (no daemons). Used by wish lists and boards.
3. **Sketch canvas** — one small drawing component storing strokes; reused by post-it notes, boards and journal pages.
4. **"Owned by user or crew" as a reusable trait** — chore lists already do it; boards, wish lists, trips and trackers should share the same code path, permissions and audit events.
5. **Offline cache in the PWA** — for trips first.
6. **Widget framework** — once the dashboard is made of widgets, every v2 feature ships its own widget instead of a bespoke dashboard section.

---

## 6. Suggested v2 order

Grouped by fit and effort, after the Phase 1b calendar MVP. All dark behind flags, starting at `Admins`, like everything else.

| Order | Feature | Why here |
|---|---|---|
| 0 | **Themes (built-in) + profile-stored appearance** | Small, mostly done already; fixes the principle-7 gap |
| 0 | **Widget dashboard + choose your home screen** | Do it before v2 features so each one arrives as a widget |
| 1 | **Trips & itinerary** | Already approved in the backlog; builds directly on events; first real use of uploads |
| 2 | **Wish lists** (+ gift claiming, unfurler) | Half-planned already (gift memory); unfurler is shared groundwork |
| 3 | **Post-it notes** | Small, very visible, high delight; brings the sketch canvas |
| 4 | **Habit + weather trackers** | Reuses Shipshape's engine; weather is automatic |
| 5 | **Vision boards** (grid first) → **room projects** (wish-list tile) | Needs uploads, unfurler and canvas — all built by now |
| 6 | **Journal shell**: reading & mood trackers, year-in-pixels, stickers, "what I share" | Needs the sharing decision (§2) and mood privacy rules |
| 7 | **Co-op goals** | Most likely to creep; easiest once trackers exist to feed them |
| 8 | **Custom themes, then sharing** | Needs the palette generator + contrast check |
| 9 | **Build-from-blocks widgets**, then "ask Claude to make one" | Needs enough sources (trackers, trips, lists) to be worth it |
| — | Amazon import | Research spike only; may not be viable |
| ✗ | Shared to-do lists | Non-goal |
| ✗ | User-written widget code | Security — §3.10 |

## 7. Open questions for later

- Personal tracker sharing: crew-owned (a) or reuse calendar shares (b)? (§2)
- Write the "wish list ≠ generic list" boundary into §1 when wish lists are approved.
- Do goals ever get steps? (Recommendation: never.)
- Upload storage limits per user/crew, and whether they become a paid-tier lever later.
- Names: journal section ("Journal"? something nautical that isn't "log"), notes ("Message in a bottle"?), boards.
- Crew dashboards and crew themes: wanted, or personal only?
- Theme gallery: just share links, or a browsable public gallery (moderation)?

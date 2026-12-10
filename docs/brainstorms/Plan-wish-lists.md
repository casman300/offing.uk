# Plan — wish lists

*Draft plan, 10 December 2026. **Not approved. Nothing here is a decision yet.** It turns [the brainstorm's](Brainstorm-2026-12-boards-lists-journals.md) §3.2 (wish lists), §3.7 (room projects) and §5.2 (link unfurler) into a buildable plan. It checks that plan against [SPEC](../SPEC.md) and asks the owner the open questions at the end. Once the plan is approved, the decisions move into a new SPEC section (§27), as Shipshape (§25) and Barometer (§26) did.*

What the owner asked for: shared wish lists, plus one place to collect all your wish lists, not just Amazon ones. Any link can go on a list. Amazon import would be nice. A fetched picture and price would be ideal, but a working link is enough. Also furniture lists per room for decorating, linked to a vision board. Everyone a list is shared with can collaborate on it.

---

## 1. Scope

**v1 (this plan, behind one flag):**

- Lists owned by **you or a crew**, and as many lists as you like: "Birthday", "Saving up for", "Living room".
- An **item** is a title plus any of: a link, a picture, a price, a quantity, notes and a "really want this" star. It needs a title or a link. A link alone is a valid item; the title then comes from the link.
- **Auto-fill** of title, picture and price from the link, best effort. If the shop blocks us, the item is a link with a title and nothing more, and that's fine.
- **Gift claiming** (§23 backlog item): people the list is shown to can mark "I'll get this". The person the list is for never sees claims.
- **Showing a list to givers** who don't own it: people you share your calendar with, and a revocable **share link** for people without accounts (grandparents, the D&D Secret Santa).
- **Gift ideas for someone else**: a private list *for* one of your People. This replaces the planned `gift_links` column (§3).
- **Received** section: "Got it" moves an item there. It's an archive, not a tick-box.
- Price **totals** per list, which is all a room list needs for v1.
- **Bulk paste**: paste many links at once. This is the honest replacement for Amazon import (§7).
- MCP: two new tools plus wish lists in `find` and the briefing (§10).
- A dashboard section (§11).

**Later (not v1):** a wish-list tile on vision boards (waits for boards); manual "refresh details"; any kind of price tracking (§8); chipping in together on one gift; a received → past-gifts log feeding gift memory; showing a passenger their own list on their pass; a desktop bookmarklet.

**Never:** affiliate rewriting of a user's link; server-side scraping of Amazon list pages; a "shopping list" (§2).

## 2. Keeping "wish list" separate from generic lists (§1)

§1 says generic shared lists aren't approved, and a list of anything is a to-do list by another name. Proposed wording for §1, to go in when this is approved:

> **Wish lists are not generic lists.** A wish-list item is a *thing* someone would like to have or be given: usually something with a link and a price. Items are *wanted*, *received* or *removed*, never *done*. There are no due dates, no assignees and no ordering by urgency. Claiming an item is a gift-giver quietly saying "I've got this one", not a task assignment. The test: **if an item is an action (a verb), it doesn't belong.** "Lamp from John Lewis" fits; "book the plumber", "buy milk" and "pack sun cream" don't. Shopping and packing lists stay unapproved.

How the product enforces this:

- There's no checkbox UI. "Got it" is a menu action that moves the item to Received.
- There's no date field anywhere on an item.
- The copy talks about *wanting*, never *doing*.
- MCP descriptions say the same thing, so Claude doesn't turn a wish list into a to-do list.

## 3. How this relates to what's already planned

- **Gift claiming (§23 backlog):** this is it. Claims live on wish-list items, not on people.
- **Gift memory & `gift_links` (§23 stretch):** `gift_links` was meant to hold registry and wish-list URLs on a person. The proposal drops that column. Instead:
  - A list can be **for one of your People** ("Ideas for Sue"). It's always owner-only, because it's data about a third party (§12 "Other people's data", §9 addresses rule).
  - Sue's own Amazon list then becomes one item on it, a link to that list.
  - Sizes, interests and the past-gifts log stay in the gift-memory stretch goal. Received items can feed the past-gifts log later.
- **People with accounts:** when one of your People is linked to an account (§6, by consent), their person page shows the wish lists they've shown to you.
- **Room projects (brainstorm §3.7):** a room list is just a list, usually crew-owned and named after the room. The board embeds it later as a tile that points at the list, so the board owns the link. No `project` or `room` table, and nothing to do with `places` or `addresses`.

## 4. Data model

```
wish_lists      id, owner(morph: user|crew), name(60), emoji(null),
                editors(crew|captains),                 ← §7 switch, as chore_lists
                for_person_id(null)                     ← "Ideas for Sue": owner-only, forced
                wisher_user_id(null),                   ← whose surprise this is (below)
                audience(owners|circle),                ← who else sees it, besides a link
                spoilers_revealed_at(null),
                created_by_user_id, timestamps, deleted_at
wish_list_links id, wish_list_id, token_hash, created_by_user_id,
                last_used_at, revoked_at, created_at    ← one active per list; hashed, ≥128-bit,
                                                          like feed_tokens / passenger pass
wish_items      id, wish_list_id, title(150), url(2048, null), notes(null),
                image_path(null), price_minor(null), currency(3, null),
                price_seen_at(null), site_name(null),
                quantity(default 1), starred(bool), position,
                status(wanted|received), received_at(null),
                fetch_status(none|pending|ok|blocked|failed), fetched_at(null),
                created_by_user_id, timestamps, deleted_at
wish_claims     id, wish_item_id, quantity(default 1),
                claimer_user_id(null), claimer_name(60, null),   ← name only for share-link claims
                release_token_hash(null),                        ← lets a link claimer undo
                note(null),                                      ← private to the claimer
                bought_at(null), released_at(null), created_at
```

Notes:

- **Owner morph, as chore lists.** Extract the shared parts of `ChoreList` (`scopeVisibleTo`, `membershipOf`, `viewableBy`, `editableBy`, the move-to-crew flow) into an `OwnedByUserOrCrew` trait. Shipshape and wish lists then share one code path (brainstorm §5.4). Shipshape's behaviour doesn't change, and its tests must still pass untouched.
- **Whose surprise (`wisher_user_id`):**
  - A user-owned list's wisher is always its owner.
  - On a crew-owned list it's optional. "Sam's birthday list" in the household crew has wisher = Sam, so Sam doesn't see claims but the rest of the crew does.
  - A joint list ("Living room") or a passenger child's list has no wisher, so everyone who can see the list sees claims. Parents coordinating a child's presents is the main use.
- **Claims are hidden by one query path.** A `WishItem::claimsVisibleTo(User|null $viewer)` method returns nothing when the viewer is the wisher, or when there's no wisher and the list is someone else's private list. Every response goes through it: Inertia props, MCP output, emails, the dashboard and the share-link page. Nothing else is allowed to read `wish_claims` directly; a Larastan rule or a test enforces that (§13).
- **Prices** are stored as integer minor units plus an ISO currency, with `price_seen_at` so the page can say "£45 when added, 3 Mar". Prices are never presented as live.
- **Images** are downloaded and stored locally. Remote images are never hotlinked: the current CSP's `img-src 'self' data:` would block them, and hotlinking would tell shops which of our users are viewing. This depends on the uploads groundwork (brainstorm §5.1), and this feature can deliver the first slice of it: private storage plus a same-origin route.
- **Soft deletes** everywhere, with undo, as Shipshape has. Deleting a list doesn't delete claims; it hides them (§6).
- `quantity` covers "4 dining chairs": several people can claim part of it, and the item shows "2 of 4 claimed" to people who are allowed to see claims.

## 5. Sharing & permissions

There are two separate questions, the same split as SPEC §7:

| Question | Answer |
|---|---|
| Who **owns and edits** the list? | Owner morph: you, or a crew (everyone aboard, or captains only, via the `editors` switch). Same as chore lists. |
| Who **sees it to buy from it**? | `audience`: **owners** (default) or **circle** = everyone you share your calendar with (any accepted level, Tagged only included). Plus an optional **share link**. |

- **Why "circle" reuses calendar shares:** gift-givers are exactly the people who don't co-own your list, so owner morph alone can't express "my friends can see my birthday list". Calendar shares already mean "people I've let into my stuff" and are offered and accepted. This is the brainstorm's option (b) for trackers, applied here. It's a list-level setting, never a per-person pick list, so §7 "no per-item share lists" holds.
- **Crew-owned lists** show to the crew, plus the share link, and not to each crewmate's calendar-share circle. That would widen who sees the list without the other crewmates agreeing. (Question 4.)
- **Claiming is responding, not editing** (§7). Anyone who can see a list can claim, including Crew under a captains-only switch, and Tagged-only friends.
- **Passengers:** they can't sign in, so they can't claim. A passenger's list (wisher = none) is edited by the crew. Showing it on their pass is later, and the pass would never show claims.
- **Share link:**
  - It's a no-account page showing the list.
  - The viewer claims by typing a name and gets a cookie, plus an undo link shown once, to release the claim.
  - Claims show there as **"Taken"** with no names. Names are only shown to signed-in viewers.
  - The owner can create, copy, revoke and regenerate the link, and sees when it was last used.
  - It's rate-limited per IP and per link. `noindex`, `Referrer-Policy: no-referrer`.
  - Honest limit: a wisher who opens their own link in a private window sees what's taken, as on every other app. The page says so to the owner.
- **AI connections:** "Allow in AI connections" on shares and crews (§12) applies. "Ideas for Sue" lists only ever go to the owner's own connections.

## 6. Keeping the surprise

How other apps do it: Elfster hides claims from the list owner, and other viewers see an item as taken but not who took it. Anyone with an Elfster list link can mark items bought without an account. Giftster is reported (by a competitor's blog, unverified) to keep reservations hidden from the owner inside private family groups. Neither documents what happens when an owner edits or deletes a claimed item, so the rules below are ours:

- **The wisher's view never changes because of claims.** No counts, no badges, no reordering, no "claimed" status, and no error messages like "can't delete — someone's claimed this". Any of those leaks the surprise. Every list's `updated_at` ignores claim writes.
- **Wisher edits a claimed item** (new colour, new link): claimers see "Changed since you claimed it", with a before/after view of the title, link and price.
- **Wisher deletes a claimed item:** for claimers it moves to "Removed from the list — you'd claimed it" on their *My claims* page, so they can stop or return a purchase. The wisher sees the normal delete and undo.
- **Wisher marks "Got it":** claimers see "They've got this now". It might be their own gift arriving, and that's fine.
- **My claims page:** everything you've claimed across lists, with "bought" ticks (a claimer's own note, not a task) and release.
- **"Show me spoilers":** the wisher can reveal claims on a list ("after my birthday"). It's typed-confirm, permanent for that list, and audited. Claimers are told the list's spoilers were revealed.
- **Email nudges:** none to the wisher, ever. Claimers get an email (via the outbox) only when an item they claimed changes or is removed.

## 7. Amazon import: recommend **no-go**, bulk paste instead

- **No API.** Amazon's official wish-list access went with its Product Advertising API changes (around 2010, with what was left reported gone by 2018). Today's tools and commercial endpoints all scrape public list pages.
- **Terms:** Amazon's Conditions of Use prohibit "any use of data mining, robots, or similar data gathering and extraction tools". Fetching a list page and pulling every item out of it is exactly that.
- **It wouldn't work anyway:** Amazon runs AWS WAF Bot Control and widely serves datacenter IPs (which a 20i host is) a 503 or CAPTCHA, with Open Graph tags missing even on a 200. Discourse's link previews broke on Amazon for this reason.
- **What we do instead:**
  1. **Bulk paste:** paste up to 50 links, one per line, and each becomes an item.
  2. **Amazon titles without fetching:** Amazon product URLs usually carry the product name as a slug (`/Some-Product-Name/dp/B0…`), so the title can come from the URL itself, with no request to Amazon. Amazon items are link + title, with picture and price added by hand if wanted.
  3. **Your Amazon list as one item:** "My Amazon list" can simply be a link item.
- Not checked: one forum post claims Amazon has removed some list-sharing features. Bulk paste doesn't depend on that either way.
- **Phone sharing:** the "Share → Offing" sheet (Web Share Target) isn't supported for PWAs on iOS Safari, and the household is all iPhone (§14). So v1 is copy-and-paste. An iOS Shortcut ("Add to Offing wish list", which opens a prefilled URL) is a cheap later option.

## 8. Price tracking: recommend **not doing it**

- It means refetching every item on a schedule. That's automated, periodic collection: on robots.txt and retailers' terms it's much weaker ground than one fetch when a user pastes a link. Amazon, the shop people most want it for, blocks us anyway.
- Cost isn't the problem: 1,000 items × 1 fetch a week over the minute-by-minute scheduler is small. Politeness, legality and blocked shops are.
- v1 shows the price **with its date**. Later, a manual "Refresh details" button (one user-initiated fetch, rate-limited) covers most of the need.
- If tracking is ever wanted: weekly, non-Amazon only, robots.txt honoured, one request per host per few seconds, and only for items someone starred "tell me if it drops".

## 9. The link unfurler

This is brainstorm §5.2: shared groundwork that boards reuse later.

### Metadata, in order of preference

1. **schema.org `Product` / `Offer` JSON-LD** (`<script type="application/ld+json">`, including `@graph` and arrays; `offers.price` + `priceCurrency`, or `AggregateOffer.lowPrice`). This is the best source for price, because shops add it for Google merchant listings.
2. **Open Graph:** `og:title`, `og:image`, `og:site_name`, and price from `product:price:amount`/`:currency` or `og:price:*`.
3. **Twitter cards,** then **microdata** `itemprop="price"`.
4. `<title>` as a last resort.

oEmbed is skipped: it's for media embeds, not shops. Parsing uses PHP's built-in `DOMDocument` plus `json_decode`, so there's no new dependency.

### How UK shops will behave

This table is a prediction, not a measurement. PR 1 includes `artisan offing:unfurl-probe <url>` to measure it **from the 20i host**, because results depend on the IP doing the fetching.

| Shop | Expected | Why |
|---|---|---|
| Amazon UK | ❌ blocked: link + slug title | WAF Bot Control; OG often absent |
| IKEA | ✅ probably | OG + JSON-LD Product |
| John Lewis | 🟡 data present, bot wall possible | JSON-LD likely; heavy bot protection |
| Argos | 🟡 | bot protection likely |
| Etsy | 🟡 | OG + JSON-LD; CAPTCHAs reported for bots |
| Not On The High Street | ✅/🟡 | OG likely |
| Small shops (Shopify etc.) | ✅ | Shopify emits OG + `og:price:*` |

The UX copes with failure: if details can't be fetched, the item quietly stays a link. There's no error, just "add a picture" and "add a price".

### Security (SSRF), about 150 lines of our own over Laravel's HTTP client

- **Scheme and port:** `http`/`https` only, ports 80 and 443 only. URLs with userinfo (`user@host`) are refused. IDN hosts are converted to punycode before checking.
- **Resolve, then check every address** (A and AAAA). Refuse private, reserved, loopback, link-local and CGNAT addresses, including `169.254.169.254` metadata, `100.64/10`, `0/8`, `::1`, `fc00::/7`, `fe80::/10`, IPv4-mapped `::ffff:` addresses, NAT64 `64:ff9b::/96`, and multicast. Odd encodings (`0x7f.1`, `2130706433`) are dealt with by validating the *resolved* IP, never the string.
- **Pin the connection to the checked IP** with cURL `CURLOPT_RESOLVE` (through `Http::withOptions`). The address we checked is then the address we connect to, which blocks DNS rebinding. Gap: if an outbound HTTP proxy is ever configured, the proxy does the resolving and pinning stops working. The code refuses to run when a proxy env var is set, unless an instance owner explicitly allows it.
- **Redirects:** followed by hand, at most 3, with every hop checked and pinned again.
- **Limits:** connect timeout 3 s, total 6 s. The body is streamed and abandoned after 1.5 MB (JSON-LD can sit below the `<head>`). Only `text/html` and `application/xhtml+xml` are accepted.
- **Images:**
  - Same pipeline, with these differences: `image/jpeg|png|webp|gif` only, at most 5 MB, and **SVG refused**.
  - Every image is decoded and **re-encoded with GD** at a 600 px maximum. That strips EXIF and makes image/HTML polyglot files impossible.
  - Images are stored privately and served from our own origin.
- **Rate limits:** 30 unfurls per user per hour; at most one request to the same shop every 2 seconds across the instance.
- **Honest User-Agent:** `OffingBot/1.0 (+https://<host>/bot)` with a short page explaining it. There's no browser disguise: being honest about who's fetching is part of the "one fetch when a user pastes a link, like a chat app's link preview" defence.
- **Untrusted text:**
  - Fetched titles and site names are trimmed, stripped of control characters and capped in length.
  - They're always rendered as text.
  - They're labelled as coming from the page when handed to an AI connection (prompt-injection hygiene).
- **Audit:** `unfurl.blocked` records the host and reason, never the full URL, because URLs can hold private tokens.

### Synchronous or queued

The brief suggested queuing every fetch, but the scheduler drains the queue once a minute, so a preview could take up to 60 s to appear. Recommendation:

- Fetch the **page synchronously** when a link is pasted. Debounce it, put it behind one throttled endpoint, and cap it at 6 s. The user sees the title and price straight away.
- **Queue the image download and bulk paste** for the scheduler, with the item showing `fetch_status=pending` until they land.

On 20i this ties up a PHP process for up to 6 s per paste, which is fine at household scale. (Question 6.)

### Package or our own code

- `securized/laravel-ssrf`, `craftcms/url-validator`, `nette/http`'s validator and others do the IP checks and pinning.
- Recommendation: **our own code.** The logic is small and well understood, a package would still need our redirect, size and content-type handling around it, and CLAUDE.md says to keep the dependency list short.
- Fallback if review finds gaps: `craftcms/url-validator`, which is small and pins every redirect hop.

## 10. MCP tools (§12)

The aim is few, broad tools, all annotated with `title` and `readOnlyHint`/`destructiveHint`, all gated on the flag plus the grant level.

| Tool | Level | Notes |
|---|---|---|
| `get_briefing` (extended) | read | Your lists (names, ids, item counts) and lists shown to you, by person. No claims, no items. |
| `find` (extended) | read | `wish_list_id` or a person returns the items. Claims follow the same `claimsVisibleTo` rule, so your own connection never sees claims on your own list. "Ideas for Sue" lists go only to the owner's connections. Fetched page text is labelled as untrusted. |
| `save_wish_item` | write-new (add) / edit (change, remove, got it) | "Add this to my birthday list." Takes a URL and/or title; uses the same unfurler, so Claude can't fetch anything the app couldn't. `destructiveHint`. |
| `claim_wish_item` | write-new | Claim or release on a list shown to you. Refused on lists you're the wisher of. `destructiveHint` (it changes what other people see). |

Server instructions add: a wish list is things to get, not things to do, so don't add tasks to it, and never tell a user what's been claimed on their own list. MCP prompts get "Gift ideas for someone's birthday", which combines the briefing's birthdays with their lists.

## 11. Dashboard and board hooks

- **Dashboard section "Gifts in the offing"**, shown when the flag is on, and later a widget (brainstorm §3.8):
  - Upcoming birthdays of people whose lists you can see ("Sue · 12 days · 3 items not yet claimed").
  - Your claims not yet marked bought.
  - Your starred items.
  - It never counts claims on your own lists.
- **Board tile:** boards will have `board_tiles(kind=wish_list, ref_id)`, so a board points at a list and the list knows nothing about boards. A list can be on several boards, and deleting a board leaves the list alone. Nothing is built for this now beyond keeping list pages embeddable as a component.

## 12. Privacy, GDPR and audit

- **Third-party data:** "Ideas for Sue" lists and link claimers' names are data about people who may never have signed up (§22). Ideas lists are owner-only and never appear in shares, feeds, crews or other people's connections. Claimer names are kept minimal (name only, no email) and are deleted with the list.
- **Account deletion:** your lists and their stored images are deleted. Your claims on other people's lists are kept but anonymised to "Someone", so the item doesn't suddenly look free and get bought twice.
- **Data export** includes your lists and items, and your claims; never claims on your own lists unless spoilers are revealed.
- **Viewer privacy:** images are served from our own origin, so shops never see who's viewing. No referrer goes out when an item link is opened.
- **Audit (`AuditLog::record`)** for everything about sharing:
  - `wish_list.created`, `.deleted`, `.restored`
  - `.moved` (owner change), `.editors_changed`, `.audience_changed`
  - `.spoilers_revealed`
  - `wish_list_link.created`, `.revoked`, `.claim` (with IP)
  - `wish_claim.created`, `.released`
  - `unfurl.blocked`

  Item edits aren't audited, on the same reasoning as chore ticks: content, not sharing. The audit log is admin-only, so claim entries don't leak to the wisher.

## 13. Build order (PR-sized, each dark behind the flag)

Flag: **`wish-lists`** (`App\Features\WishLists`, `Rollout::Admins`), listed in `Features`. The unfurler has no flag of its own: nothing calls it until wish lists do.

0. **Spec PR:** new SPEC §27, the §1 wording (§2 above), §6 tables, §23 updates (gift claiming → §27; `gift_links` superseded). Docs only.
1. **Unfurler groundwork:** `App\Support\Links\SafeFetcher` (with a `Resolver` interface for tests), `PageMetadata` parser, `ImageStore` (GD re-encode, private disk, same-origin route), `offing:unfurl-probe`. Run the probe on staging and fill in the §9 table.
2. **`OwnedByUserOrCrew` trait** extracted from `ChoreList`, with no behaviour change; Shipshape tests untouched and green.
3. **Wish lists core (private):** lists and items CRUD, add-by-link with a live preview, Received, totals, soft delete and undo, bulk paste with Amazon slug titles.
4. **Sharing and claims:** crew-owned lists, editors switch, `wisher_user_id`, audience=circle, lists on person pages, `claimsVisibleTo`, My claims, change/removal notices, spoilers reveal.
5. **Share links:** token page, name claims plus undo, revoke/regenerate, rate limits, `noindex`.
6. **Ideas for a person** (`for_person_id`) on the person page; dashboard section.
7. **MCP:** briefing/find extensions, `save_wish_item`, `claim_wish_item`, instructions and prompt.
8. **Guide page** (`docs/guide/`), then promote the flag to Beta.

Later: board tile (with boards), "Refresh details", desktop bookmarklet and iOS Shortcut, past-gifts log.

## 14. Test plan

- **SSRF table tests** through a fake `Resolver`:
  - Loopback in every encoding, `[::1]`, `[::ffff:127.0.0.1]`, `169.254.169.254`, `localhost.`.
  - Private ranges, CGNAT, NAT64.
  - `file://`, `gopher://`, ports 22/6379, userinfo.
  - A public host that resolves to a private IP (rebinding).
  - A redirect to a private IP, and more than 3 redirects.
  - Wrong content type, oversized and slow bodies (fixture server), and a proxy env var present.
- **Parser tests** on small synthetic fixtures covering JSON-LD (`@graph`, arrays, AggregateOffer), OG and `product:price`, microdata, missing everything, and hostile titles (control characters, huge strings, HTML).
- **Image tests:** EXIF stripped, SVG refused, polyglot re-encoded, oversized refused.
- **Spoiler-leak suite:** for the wisher, render every page, Inertia prop set, MCP tool result, email and dashboard response, and assert that no claimer name, claim count or claim status appears anywhere in the payload (a helper scans the whole response). Includes the edge cases from §6: delete, got-it and edit of a claimed item; error messages; `updated_at`.
- **Permissions matrix:**
  - Owner, crew under each editors setting, captain, circle at each share level, non-shared user, link viewer and passenger.
  - Actions: view, edit, claim, release, reveal spoilers.
  - "Ideas for Sue" is invisible to everyone else, including the owner's partner and AI connections on shares.
- **Account deletion:** lists and images gone; claims anonymised.
- **Real flow (CLAUDE.md):** boot the app, add an item by pasting a real link (allowed host in the probe), share it with a second user, claim it, and confirm in Playwright that the wisher's page is unchanged. Open the share link logged out and claim by name.

## 15. Risks

- **Scope creep into generic lists:** "can I put 'buy milk' on it?" Mitigation: the §2 test, written into SPEC, no checkbox UI, and no dates.
- **Spoiler leaks through side channels:** counts, ordering, timestamps, error messages, emails, AI output. Mitigation: a single read path plus the leak suite.
- **Auto-fill feels broken:** Amazon is the shop people use most and it will mostly fail. Set the expectation in copy ("Amazon doesn't share details with us. Add a picture if you like.").
- **SSRF:** our biggest new attack surface. Mitigation: the design in §9, tests, and a security review on PR 1.
- **Disk quota:** stored images (§22 backups). At 600 px WebP, about 50 KB each, 1,000 items is about 50 MB. Watch it; per-user caps can come with uploads.
- **20i process limits** with synchronous fetches: capped at 6 s and throttled; fall back to queue-only if staging shows pressure.
- **Prompt injection** from page titles into AI connections: capped, sanitised and labelled.
- **Legal:** one user-initiated fetch per pasted link, honest User-Agent and no list scraping is the defensible line; price tracking would weaken it (§8).

---

## Questions for the owner

Reply with something like "yes to all except 3 and 7". Each question has my recommended answer.

1. **Wording:** add the §2 boundary ("an item is a thing, never an action; shopping and packing lists stay unapproved") to SPEC §1? *Recommended: yes.*
2. **Item without a link:** allow title-only items ("a nice candle, any brand")? *Recommended: yes. A title or a link is required, not always a link.*
3. **Showing lists to givers:** `audience = owners | circle`, where circle = everyone you share your calendar with (any level), plus an optional share link. No per-person pickers. *Recommended: yes.*
4. **Crew-owned lists:** visible to the crew (plus share link) only, and **not** to each crewmate's calendar-share circle? *Recommended: yes.*
5. **Whose surprise:** user lists hide claims from the owner; crew lists can name one crewmate as the wisher; joint and passenger lists show claims to everyone aboard. *Recommended: yes.*
6. **Fetching:** fetch the page synchronously on paste (6 s cap); queue images and bulk paste. *Recommended: yes, rather than queuing everything (up to a minute's wait).*
7. **Amazon import:** no-go; ship bulk paste plus Amazon titles from the URL slug instead. *Recommended: yes.*
8. **Price tracking:** not in v1, nor planned; show "price when added" and add a manual "Refresh details" later. *Recommended: yes.*
9. **SSRF guard:** write our own (about 150 lines, fully tested) rather than add a package. *Recommended: yes, with `craftcms/url-validator` as the fallback.*
10. **`gift_links`:** drop the planned column and use owner-only "Ideas for <person>" wish lists instead. *Recommended: yes.*
11. **Share-link claims:** name only, no email; claims show as "Taken" without names on the link page. *Recommended: yes.*
12. **Spoilers:** the wisher can reveal claims per list (typed-confirm, permanent, audited); no automatic reveal after a birthday. *Recommended: yes, and add auto-reveal later if missed.*
13. **Affiliate links:** none in wish lists, ever, including on items users add. If gift *suggestions* ever carry them (principle 8), they get an "Ad" label next to each link and stay off by default on self-hosted instances. *Recommended: yes.*
14. **Order:** wish lists follow trips in the brainstorm's v2 order, but PR 1 (unfurler) and PR 2 (owner trait) could start any time, since boards need the unfurler too. *Recommended: yes, start them early.*
15. **Flag name:** `wish-lists`, one flag covering everything above. *Recommended: yes.*

---

## Sources

- Amazon wish-list API history: [SitePoint](https://www.sitepoint.com/community/t/amazon-api-user-wish-list-items/31070), [splitbrain.org (2010)](https://www.splitbrain.org/blog/2010-10/28-amazons_api_pisses_me_off_again), [SearchApi wishlist endpoint](https://www.searchapi.io/docs/amazon-wishlist-api), [Tom's Guide forum (unverified sharing change)](https://forums.tomsguide.com/threads/amazon-is-killing-one-of-its-most-underrated-features-%E2%80%94-this-sucks.514852)
- Amazon Conditions of Use clause: [ConductAtlas summary](https://conductatlas.com/platform/amazon/amazon-conditions-of-use/provision/CA-P-018441/prohibition-on-data-mining-and-scraping-tools/)
- Amazon blocking previews: [Discourse: Amazon onebox broken](https://meta.discourse.org/t/amazon-onebox-broken/199373?tl=en), [Discourse: Amazon links failing](https://meta.discourse.org/t/amazon-links-are-failing-to-onebox/181942?tl=en), [HackerNoon 2026](https://hackernoon.com/i-tried-every-way-to-scrape-amazon-in-2026-here-is-what-actually-works)
- Structured data: [Google merchant listing (Product, Offer)](https://developers.google.com/search/docs/appearance/structured-data/merchant-listing), [schema.org/price](https://schema.org/price)
- SSRF packages: [securized/laravel-ssrf](https://packagist.org/packages/securized/laravel-ssrf), [craftcms/url-validator](https://root.packagist.org/packages/craftcms/url-validator), [Nette SSRF protection](https://doc.nette.org/en/http/ssrf)
- Claim hiding: [Elfster help: marking bought](https://help.elfster.com/knowledge/how-do-i-mark-an-item-as-purchased-on-someones-wish-list), [GiftList on Giftster (competitor blog)](https://giftlist.com/blog/elfster-alternatives)
- Affiliate labelling: [ASA affiliate marketing](https://www.asa.org.uk/advice-online/affiliate-marketing.html), [Amazon Associates UK disclosure](https://affiliate-program.amazon.co.uk/help/node/topic/GHQNZAU6669EZS98), [ASA ruling A25-1322117](https://www.asa.org.uk/rulings/guangzhoushi-yingyi-maoyi-youxiangongsi-a25-1322117-guangzhoushi-yingyi-maoyi-youxiangongsi.html)

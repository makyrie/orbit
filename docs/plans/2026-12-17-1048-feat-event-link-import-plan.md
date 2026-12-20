---
title: Event Link Import - Plan
type: feat
date: 2026-12-17
topic: event-link-import
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
deepened: 2026-12-18
---

# Event Link Import - Plan

## Goal Capsule

- **Objective:** Any Perihelion poster can share an event they found on Luma, Meetup, Eventbrite, or a similar event page without retyping its details: they hand over the link, check the prefilled details, pick a tier, and post.
- **Means:** An import-from-link step on the existing New Activity form, backed by a poster-only endpoint that safely reads the page (KTD1, KTD2).
- **Product authority:** The Product Contract below governs behavior. Key Technical Decisions govern mechanism within it. Implementation Units override neither. Share-sheet/bookmarklet entry points, email forwarding, browser extensions, and calendar sync are not active scope.
- **Execution profile:** One pull request from a feature branch, never `main`. Units land in order U1, U2, U3, U4.
- **Stop conditions:** Stop and ask before shipping if address pinning (KTD2) cannot be confirmed on the real cURL transport (manual check M8), or if a public Luma event page does not import title and start time in manual verification.
- **Who finishes:** `ce-work` implements and verifies; Sarah reviews and merges the PR.
- **Open blockers:** None.

---

## Product Contract

Product Contract preservation: changed: R9 — links that fail validation stay in the import box instead of the Link field (user-approved during planning). Added R12–R15 from planning decisions the user confirmed; AE1 reworded because the form pre-selects a tier. Outstanding Questions resolved in place.

### Summary

The New Activity form gains an "import from link" step. A poster pastes an event page URL, Perihelion reads the event details the page publishes and fills in the empty form fields, and the poster reviews, picks a tier, and posts as they do today. Nothing is posted, saved, or synced automatically.

### Problem Frame

High-frequency organizers often find and sign up for events on Luma, Eventship, Meetup, or similar services. To invite their people through Perihelion they currently copy the title, time, venue, address, and description field by field into the New Activity form. That friction falls on exactly the people Perihelion exists for, and every invitation that does not go out because copying felt like a chore is a hang that does not happen. Posters work from both phones and laptops, and Perihelion is meant for many organizers, not only its maker, so any fix that requires installing something or configuring a shared calendar would leave most posters behind.

### Key Decisions

- **Built for every poster with zero setup.** Rationale: Perihelion is meant to serve any organizer, and setup friction is what kills adoption. Governs R2. (session-settled: user-directed — chosen over building only for the maker's own workflow: other posters must be able to use it without setup)
- **Import is deliberate and one event at a time.** Rationale: not every event a poster attends is one they want to broadcast, and creating an activity notifies subscribers immediately. Governs R1, R3. (session-settled: user-directed — chosen over an auto-collected draft inbox from a connected calendar: posters choose what to broadcast)
- **Paste-a-link on the New Activity form is the first version.** Rationale: the smallest change that meets every poster, phone and desktop; later entry points reuse the same reading step. Governs R1, R2, R5. (session-settled: user-directed — chosen over adding a bookmarklet and share target in v1, email forwarding, and a browser extension: least added scope that meets all constraints)
- **Google Calendar-only events are out of scope.** Rationale: events with no public page are rare among what posters broadcast. (session-settled: user-directed — chosen over requiring calendar coverage: posters type those by hand)
- **Import fills the form; it never posts.** Rationale: posting notifies subscribers, so a human review step is required. Governs R3, R13. (session-settled: user-approved — proposed with the notify-on-create tradeoff shown; user confirmed)
- **The poster always chooses the tier.** Rationale: commitment level is the poster's call and cannot be read from an event page. Governs R7. (session-settled: user-approved — proposed in the scoping synthesis; user confirmed)
- **Times import as the event's own local clock time, or not at all.** Rationale: matches how Perihelion stores times as the clock time entered; a guessed time would mislead subscribers. Governs R6, R15. (session-settled: user-approved — proposed in the brainstorm and planning syntheses; user confirmed)
- **A failed or partial import never blocks posting.** Rationale: the manual path must stay as good as today. Governs R9, R10. (session-settled: user-approved — proposed in the scoping synthesis; user confirmed)
- **Import never overwrites what the poster typed.** Rationale: re-importing or importing late must not destroy edits. Governs R12. (session-settled: user-approved — chosen over overwriting all imported fields: proposed in the planning synthesis; user confirmed)
- **Unsafe or invalid links never reach the Link field.** Rationale: a rejected address should not be one click from being posted to subscribers. Governs R9, R11. (session-settled: user-approved — chosen over keeping every pasted link in the Link field: proposed in the planning synthesis; user confirmed)

### Requirements

**Entry point**

- R1. The New Activity form offers a field to paste an event page URL and import it, ahead of the manual fields.
- R2. Import works the same in mobile and desktop browsers, with no install, extension, connected account, or per-poster setup.
- R3. Import never creates, saves, or posts an activity; it only fills in the form, and the poster submits it the same way they do today.
- R13. Import runs when the poster presses the Import button or Enter in the import field, and neither action submits the New Activity form.

**What gets imported**

- R4. When the page provides them, import fills title, date and time, location name, location address, and description, and sets the external URL field to the pasted link.
- R5. Import reads the standard structured event data that event platforms publish for search engines, so Luma, Meetup, and Eventbrite links that serve that data import at least a title and start time.
- R6. Date and time are filled with the event's local clock time as the event page states it, without converting to the poster's time zone.
- R7. Every imported field stays editable before posting, and import never changes tier, audience, attendee visibility, or the "date is approximate" option.
- R8. Imported descriptions arrive as plain text, as published, with no summarizing or rewriting.
- R12. Import fills only fields that are empty when the result arrives and never overwrites text the poster entered, including on a second import.
- R14. For online-only events, the location name is "Online" and no join link is placed in the address.
- R15. When the page gives no local clock time (a UTC-only time or a date without a time), date and time stay empty and the status message says so.

**When import falls short**

- R9. When a valid public link cannot be read or has no event data, the external URL field receives the pasted link, any page title found fills the title, and a short message tells the poster which details to fill in by hand. A link that fails validation (R11) stays in the import box only, with a message saying it can't be imported.
- R10. Pages that require a login or are members-only are handled as an unreadable page under R9, since Perihelion reads pages as an anonymous visitor.

**Safety**

- R11. Only logged-in posters can use import, and it only fetches public web addresses, never addresses on the server's own or private networks.

### Key Flows

- F1. Import an event from a link
  - **Trigger:** A poster opens New Activity with an event page URL copied from Luma, Meetup, Eventbrite, or similar.
  - **Steps:** Poster pastes the link and presses Import or Enter; Perihelion reads the page; empty form fields fill with what was found, or the status message explains what could not be imported; the poster reviews and edits, picks a tier, sets visibility options, and posts.
  - **Outcome:** An activity is created through the normal path, and subscribers are notified as for any new activity.
  - **Covered by:** R1, R3, R4, R7, R9, R12, R13

```mermaid
flowchart TB
  A[Poster pastes event link and presses Import] --> B{Link valid and public?}
  B -->|no| X[Link stays in import box, message shown]
  B -->|yes| C[Perihelion reads the page]
  C -->|event data found| D[Empty fields prefilled]
  C -->|no data, blocked, or login required| E[Link and any title filled, message shown]
  D --> F[Poster reviews, picks tier, posts]
  E --> F
  X --> F
  F --> G[Activity created, subscribers notified as today]
```

### Acceptance Examples

- AE1. **Covers R4, R5, R7.** **Given** a public Luma event page with a title, start time, venue, address, and description, and an empty form, **when** the poster imports its link, **then** those five fields and the external URL are filled in, the tier keeps whatever was selected before, and nothing has been posted.
- AE2. **Covers R6.** **Given** a poster whose own time zone is New York, **when** they import a London event listed for 7:00 PM, **then** the form shows 7:00 PM on that date.
- AE3. **Covers R9.** **Given** a venue page with no structured event data, **when** the poster imports it, **then** the external URL holds the link, the title holds the page title if one exists, a message names the details to fill in, and the poster can complete and post the form.
- AE4. **Covers R10.** **Given** a members-only event page that shows a login wall to visitors, **when** the poster imports it, **then** the result matches AE3 rather than an error that blocks the form.
- AE5. **Covers R9, R11.** **Given** a pasted URL that points to a private network or server-internal address, **when** import runs, **then** nothing is fetched, the Link field is unchanged, and the poster sees a message that the link can't be imported.
- AE6. **Covers R12.** **Given** a poster who already typed a title and description, **when** they import a link whose page has a different title, **then** their title and description stay as typed and only the empty fields fill.
- AE7. **Covers R13.** **Given** a poster with a pasted link in the import field, **when** they press Enter, **then** the import runs and the New Activity form is not submitted.
- AE8. **Covers R15.** **Given** an event page whose start is given only as a UTC time, **when** the poster imports it, **then** title and location fill, date and time stay empty, and the message asks the poster to enter the time.

### Success Criteria

- Posting a typical Luma event takes paste, review, tier, and post, with no field copied by hand.

### Scope Boundaries

**Deferred for later**

- One-tap entry points that reuse this import: a desktop bookmarklet and "Share to Perihelion" from a phone, including pulling the link out of shared text.
- Forwarding confirmation emails or calendar invites to a per-poster address.
- A browser extension that reads pages in the poster's own logged-in browser.
- Calendar sync or an auto-collected inbox of draft activities.
- Events that exist only in a personal Google Calendar with no public page.
- Importing images, ticket prices, end times, or organizer details.

**Not part of this work**

- Changing how tier, audience, or attendee visibility are chosen.
- Summarizing or rewriting imported descriptions.
- Getting past bot protection (Cloudflare challenges, CAPTCHAs) on sites that block automated reads; those links fall back per R9.
- Considered, not built: stripping tracking or personal-token parameters from the pasted link. The same link can already be pasted by hand today; revisit if posters report leaking personal ticket links.
- Considered, not built: reading platform-specific app data (such as Luma's embedded page state) to recover a local time zone for UTC-only times. Luma's structured data already carries a local offset; revisit if UTC-only times turn out to be common.
- Considered, not built: a per-poster concurrency lock, a site-wide or per-host fetch limit, and an hourly byte cap. The per-request size and time caps plus the per-poster rate limit bound the cost of abuse; revisit if logs show posters exhausting PHP workers.
- Considered, not built: trimming site-name suffixes (such as " · Luma") from fallback page titles. The title is visible and editable before posting, and Luma pages import through structured data instead.
- Considered, not built: caching import results. Requests are poster-initiated and rate-limited, and the brainstorm asked that nothing be saved.
- Considered, not built: a warning when the imported date is in the past. The form already accepts past dates; revisit if posters post stale events by mistake.

#### Deferred to Follow-Up Work

- Correct the outdated "UTC datetime" wording in `includes/class-orbit-activity.php` and in `docs/solutions/ui-bugs/virtual-page-title-nav-and-datetime-display.md`; times are stored as entered.

### Dependencies / Assumptions

- Luma event pages serve schema.org Event data in the initial HTML with a local offset on `startDate` (observed on a live page during planning).
- Eventship returned a Cloudflare challenge to an automated request during planning, so Eventship links are expected to fall back per R9.
- Meetup and Eventbrite structured data is reported by third parties but unverified here; either may block automated reads, in which case links fall back per R9.

### Sources / Research

- New Activity form, rendered by `[orbit_new_activity]` at `/new-activity/`: `includes/class-orbit-shortcodes.php` (form around the `orbit_new_activity` callback; Link field `orbit-url`; tier select pre-selects "I'm going").
- Times are stored as the clock time the poster typed, with no time zone conversion: `includes/class-orbit-shortcodes.php` (`format_datetime` docblock).
- The web form posts through REST, and creation immediately dispatches notifications: `includes/class-orbit-rest-activity.php` (`Orbit_Activity::create` followed by `Orbit_Notifier::dispatch_for_activity`).
- The only outbound HTTP today is `wp_remote_post` to Twilio: `includes/class-orbit-twilio.php`.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **A new poster-only `POST orbit/v1/event-import` REST route returns prefill data and never writes.** It reuses `Orbit_REST_Activity::can_create_activity` as its permission callback and core's REST cookie nonce. Every fetch or parse outcome returns HTTP 200 with a `found` flag, a `reason` code (`ok`, `invalid_url`, `blocked`, `login_required`, `no_event_data`, `fetch_failed`), a `prefill` object, and a `notes` list. Only auth (401/403), bad request shape (400), and rate limiting (429) use error statuses. Rationale: the client must tell an unsafe link (R9's second sentence) from an unreadable page, and scrape failures are normal outcomes, not errors.
- KTD2. **Fetching adds its own safety layer on top of `wp_safe_remote_get`.** Core resolves hosts once over IPv4 and leaves DNS rebinding and IPv6 gaps. Before each request and each redirect hop the fetcher:
  1. Accepts only `http`/`https` on default ports, with no userinfo and a URL under 2,048 characters. It rejects IP-literal hosts in every spelling (dotted, decimal, octal, hex, bracketed IPv6), `localhost`, `*.local`, `*.localhost`, `*.internal`, and the site's own host.
  2. Resolves A and AAAA records and rejects the host if it has no records or if any record falls in an explicit CIDR denylist, matched in binary after normalizing IPv4-mapped and IPv4-embedding IPv6 forms. The denylist covers loopback, private, link-local, CGNAT `100.64/10`, `0/8`, `192.0.0/24`, `198.18/15`, documentation, multicast, and reserved ranges, plus `::`, `::1`, `fc00::/7`, `fe80::/10`, `64:ff9b::/96`, 6to4, and Teredo. PHP's `filter_var` range flags are not relied on, because their coverage differs across PHP 8.x versions.
  3. Pins the connection to one vetted address through `CURLOPT_RESOLVE` on the `http_api_curl` hook, scoped to this request. IPv6 entries use bracket form. The same hook sets `CURLOPT_FOLLOWLOCATION` off, restricts `CURLOPT_PROTOCOLS` and `CURLOPT_REDIR_PROTOCOLS` to HTTP and HTTPS, sets `CURLOPT_ENCODING` to `identity` so cURL never decodes a compressed body, sets `CURLOPT_PROXY` to an empty string so environment proxy variables are ignored, sets `CURLOPT_MAXFILESIZE` to 1 MB as an early reject when a length is declared, and sets `CURLOPT_TIMEOUT_MS` to the remaining time budget.

  Redirects are followed manually (`redirection` 0, at most 3 hops, relative `Location` resolved), and every hop repeats steps 1–3 with its own vetted address. The whole import has one 8-second wall-clock budget covering DNS lookups and every hop; each hop gets what remains, and a spent budget returns `fetch_failed`. The 1 MB cap rests on the `limit_response_size` request argument (1 MB plus one byte), which WordPress enforces while the body streams, including chunked bodies with no declared length. A body that reaches the cap, or a response with a non-identity `Content-Encoding`, returns `fetch_failed`. Requests also send `Accept-Encoding: identity` with `decompress` off. Responses must be HTML, `sslverify` stays on, and requests carry an honest Perihelion user agent with no cookies. The fetcher returns `fetch_failed` rather than fetching unpinned in two cases: the active transport is not cURL, or WordPress would route the request through a configured proxy (`WP_PROXY_HOST`). Rationale: R11 is a security boundary that is expensive to retrofit, and a poster account is not a trusted network position.
- KTD3. **The resolver is injectable.** The fetcher takes a host-resolution callable that defaults to the real DNS lookup, so tests can simulate public, private, and mixed A/AAAA answers offline. The HTTP layer is mocked through the `pre_http_request` filter. A mocked request never reaches the `http_api_curl` hook, so the fetcher builds each hop's cURL options in a pure function (vetted host and address to the `CURLOPT_RESOLVE` entry, plus the protocol, encoding, proxy, size, and time options) that tests call directly. Tests assert the hook is added and removed around each mocked request. One manual check confirms a real request is pinned. Rationale: SSRF behavior must be proven without network access or a debug bypass.
- KTD4. **Parsing uses `DOMDocument` and `DOMXPath` on the fetched HTML, not regex.** The parser:
  - collects every `application/ld+json` block, tolerating invalid blocks, flattening top-level arrays and `@graph`, and matching the Event type family (including string or array `@type` and schema.org prefixes);
  - with several Events, picks the one whose `url` or `@id` matches the final fetched URL, falls back to the only Event when there is one, and otherwise reports `no_event_data`;
  - falls back to `og:title`, then `<title>`, for the title only (R9), never for description or dates;
  - never follows URLs found in the page.

  It loads HTML as UTF-8 with libxml errors suppressed and the previous libxml error state restored. Rationale: real pages vary in attribute order and nesting, and Luma emits extra attributes on its JSON-LD script tags.
- KTD5. **Event times are extracted by wall-clock pattern, never converted.** A strict ISO 8601 pattern keeps the written date and clock time and drops any numeric offset, producing the `YYYY-MM-DDTHH:mm` value the form's `datetime-local` input expects. `Z`-only times, date-only values, and invalid dates yield an empty date-time plus an R15 note. Rationale: `strtotime`, `DateTime` zone changes, and `wp_date` would shift times into the server or site zone (R6).
- KTD6. **Import is stateless and rate-limited per poster.** It uses `Orbit_Rate_Limiter::attempt` keyed by user ID, allowing 20 imports per hour, and returns 429 beyond that. It stores no import results, transients, options, or schema. The limiter's read-then-write transient can let parallel requests overshoot the limit slightly. That is accepted, because the 1 MB cap and 8-second deadline bound each request. Rationale: the limit bounds outbound traffic from a compromised or careless account, and "nothing is saved" rules out a result cache.
- KTD7. **Server-side output is sanitized and sized to the form's rules.** Text is HTML-entity-decoded once, then tags are stripped after decoding so decoded markup cannot survive. A returned `prefill.url` passes `esc_url_raw` and an HTTP(S)-only check. Descriptions keep paragraph and line breaks as newlines and are capped at 5,000 characters. Title and location name are truncated to 300 characters to match `Orbit_Activity` validation. Address lines are joined from the postal address parts. Rationale: imported values must post cleanly through the existing create path.
- KTD8. **The import control is its own small region at the top of the New Activity form.** It has an `orbit-import-url` field, an Import button with `type="button"`, and a persistent `role="status"` / `aria-live="polite"` message region. The JavaScript:
  - intercepts Enter in the import field;
  - keeps its own in-flight guard, released when the response arrives or the client timeout aborts the request;
  - re-checks emptiness of each field when the response arrives, then sets values through `.value` only;
  - writes status messages through `textContent` only, built from fixed localized strings, never from fetched text.

  Rationale: the existing submit handler would post the activity on Enter (R13), and the existing `showMessage` helper is transient and not announced.

### High-Level Technical Design

The server-side pipeline has several gates, each ending in a reason code (KTD1):

```mermaid
flowchart TB
  R[POST event-import with url] --> P{Poster and nonce valid?}
  P -->|no| E401[401 or 403]
  P -->|yes| L{Under rate limit?}
  L -->|no| E429[429]
  L -->|yes| T{cURL transport and no proxy?}
  T -->|no| FF[200 reason fetch_failed]
  T -->|yes| V{URL shape safe?}
  V -->|no| IU[200 reason invalid_url]
  V -->|yes| D{All A and AAAA records public?}
  D -->|no| IU
  D -->|yes| F[Pinned fetch, 1 MB, remaining time budget]
  F -->|3xx| H{Hop count under 3 and budget left?}
  H -->|yes| V
  H -->|no| FF
  F -->|challenge page or 403/429| BL[200 reason blocked]
  F -->|login redirect or wall| LG[200 reason login_required]
  F -->|transport error, non-HTML, over 1 MB, budget spent| FF
  F -->|200 HTML| X[Parse JSON-LD, then title fallback]
  X -->|Event found| OK[200 reason ok with prefill and notes]
  X -->|no Event| ND[200 reason no_event_data with title if any]
```

### Implementation Constraints

- Follow WordPress Coding Standards and the repo's existing static-class style (`Orbit_*` classes in `includes/`, loaded from `orbit.php`, discovered by Composer's classmap).
- Do not hook `http_request_host_is_external` or widen `http_allowed_safe_ports` globally. Any request-scoped hook is removed in a `finally` path.
- Return generic messages to the browser. Never return fetched HTML, resolved IPs, or raw `WP_Error` text.

---

## Implementation Units

### U1. Safe page fetcher

**Goal:** Fetch a public event page with the safety rules KTD2 owns and classify the outcome.

**Requirements:** R10, R11; KTD2, KTD3, KTD6.

**Dependencies:** None.

**Files:**
- Create `includes/class-orbit-event-import-fetcher.php`
- Modify `orbit.php` (require the new class)
- Test `tests/OrbitEventImportFetcherTest.php`

**Approach:**
1. Validate the URL shape, then resolve and vet every A/AAAA record through the injectable resolver.
2. Issue `wp_safe_remote_get` with `redirection` 0, the size cap, timeout, and headers from KTD2, adding the pinning hook for this request only and removing it afterwards.
3. On 3xx, resolve `Location` against the current URL and repeat validation for up to 3 hops. Classify a hop to a login or sign-in path as `login_required`.
4. Classify Cloudflare challenge pages, 403, and 429 as `blocked`, non-HTML or transport errors as `fetch_failed`, and return the body, final URL, and charset for HTML 200 responses.

**Patterns to follow:** Error handling around `wp_remote_post` in `includes/class-orbit-twilio.php`; static class style of `includes/class-orbit-rate-limiter.php`.

**Test scenarios:**
- Covers AE5. Rejects `http://127.0.0.1/`, `http://169.254.169.254/`, `http://10.0.0.5/`, and `http://[::1]/` without any HTTP call.
- Rejects a hostname whose resolver returns a private A record.
- Rejects a hostname with a public A record and a private AAAA record.
- Rejects `file://`, `ftp://`, and `gopher://` schemes, a URL with `user:pass@`, a non-default port such as `:8080`, and a URL over 2,048 characters.
- Rejects a URL whose host equals the site's own host, and the hosts `localhost`, `printer.local`, and `metadata.internal`.
- Rejects numeric host spellings `2130706433`, `0x7f.0.0.1`, and `0177.0.0.1`.
- Rejects hostnames resolving to each denylisted range: `100.64.1.1`, `192.0.0.8`, `198.18.0.1`, `::ffff:10.0.0.1`, `64:ff9b::a00:1`, `fd00::1`, `fe80::1`, and a 6to4 address embedding `127.0.0.1`.
- Rejects a hostname whose resolver returns no records.
- Returns `fetch_failed` without a request when `WP_PROXY_HOST` would route the request through a proxy.
- Passes `limit_response_size` of 1 MB plus one byte, and returns `fetch_failed` for a body that reaches it and for a response with `Content-Encoding: gzip`.
- The cURL option builder, called directly, returns the vetted `host:port:address` resolve entry (bracketed for IPv6), identity encoding, an empty proxy, HTTP(S)-only protocols, and redirects off.
- On a two-hop redirect, the option builder receives each hop's own vetted address, and an `http` to `https` hop on the same host is allowed.
- With a stubbed clock, a redirect chain whose hops use up the 8-second budget returns `fetch_failed` before the next hop.
- Follows a 302 from a public host to another public host and returns the final URL.
- Returns `invalid_url` when a redirect points to a private address, and does not request the second hop.
- Returns `fetch_failed` after a fourth redirect hop.
- Classifies a 403 response whose body is a Cloudflare challenge page as `blocked`.
- Classifies a redirect to a `/login` or `/signin` path as `login_required`.
- Classifies an `application/pdf` response as `fetch_failed`.
- Removes the pinning hook after both successful and failed requests.

**Verification:** All fetcher tests pass offline. No real network calls occur in the suite.

### U2. Event page parser

**Goal:** Turn fetched HTML into prefill values and notes per R4–R8, R14, and R15.

**Requirements:** R4, R5, R6, R8, R14, R15; KTD4, KTD5, KTD7.

**Dependencies:** None. It is a pure function of HTML plus the final URL.

**Files:**
- Create `includes/class-orbit-event-import-parser.php`
- Modify `orbit.php` (require the new class)
- Test `tests/OrbitEventImportParserTest.php`
- Create fixtures under `tests/fixtures/event-import/`: hand-built HTML files modeled on real page shapes, not copies of third-party pages

**Approach:**
1. Load the HTML into `DOMDocument` per KTD4 and collect Event candidates from all JSON-LD blocks.
2. Select one Event per KTD4.
3. Map `name`, `startDate` (via KTD5), `location` (Place name, PostalAddress parts or string, VirtualLocation per R14), and `description` to the prefill fields, sanitized per KTD7.
4. With no Event, return `no_event_data` with the `og:title` or `<title>` text as the title when present.

**Test scenarios:**
- Covers AE1. A Luma-shaped fixture (JSON-LD script with extra attributes, Place with nested PostalAddress, `startDate` `2026-05-23T09:00:00.000+09:00`) yields title, `2026-05-23T09:00`, venue, joined address, and plain-text description.
- Covers AE2. `startDate` `2026-06-12T19:00:00+01:00` yields `2026-06-12T19:00`.
- `+0530` without a colon, a lowercase `t` separator, and a space separator each keep the written clock time.
- Covers AE8. A `Z`-only start yields an empty date-time and a "time not provided" note.
- A date-only start yields an empty date-time and a note.
- `2026-02-30T10:00` and `24:00` yield an empty date-time.
- An Event inside `@graph`, an `@type` array `["Event","SocialEvent"]`, and a `MusicEvent` type are each recognized.
- With two Events, the one whose `url` matches the final URL is chosen. With two non-matching Events the result is `no_event_data`.
- An invalid JSON-LD block next to a valid one still yields the valid Event.
- A VirtualLocation-only event yields location name "Online" and an empty address.
- A location given as a plain string fills location name.
- A name containing `&amp;amp;` decodes once to `&amp;`, and an HTML description with `<br>` and `<li>` becomes newline-separated plain text.
- A 400-character name is truncated to 300 characters.
- An OG-only page yields the `og:title` as title, no description, an empty date-time, and `no_event_data`.
- A page with only a `<title>` yields that title and `no_event_data`.
- Covers AE3. An empty body yields `no_event_data` with no title and no PHP warnings.

**Verification:** Parser tests pass, and no libxml warnings leak into test output.

### U3. Event import REST endpoint

**Goal:** Expose the fetcher and parser to posters through the KTD1 contract.

**Requirements:** R3, R9, R10, R11; KTD1, KTD6.

**Dependencies:** U1, U2.

**Files:**
- Create `includes/class-orbit-rest-event-import.php`
- Modify `includes/class-orbit-rest-api.php` (register the route alongside the other resource classes)
- Modify `orbit.php` (require the new class)
- Modify `README.md` (add the endpoint to the Poster REST table)
- Test `tests/OrbitRestEventImportTest.php`

**Approach:**
1. Register `POST /orbit/v1/event-import` with a required `url` string argument and `can_create_activity` as permission callback.
2. Apply the KTD6 rate limit before any fetch.
3. Run the fetcher, run the parser on HTML results, and return the KTD1 response shape. On non-`invalid_url` failures, return the submitted URL as `prefill.url` so the client fills the Link field per R9.

**Patterns to follow:** Route registration and permission callbacks in `includes/class-orbit-rest-activity.php`; `WP_Error` shape with `status`; `dispatch()` helper and poster/subscriber fixtures in `tests/OrbitRestActivityTest.php`.

**Test scenarios:**
- A logged-out request returns 401.
- A subscriber without poster capability returns 403.
- A request missing `url` returns 400.
- Covers AE1. A poster request with a mocked Luma-shaped page returns 200, `found` true, reason `ok`, and the expected prefill.
- Covers AE5. A private-address URL returns 200 with reason `invalid_url`, no `prefill.url`, and no HTTP call.
- Covers AE3. A mocked page without event data returns `no_event_data` with `prefill.url` set to the submitted link.
- Covers AE4. A mocked login redirect returns `login_required` with `prefill.url` set.
- The 21st request within an hour from the same poster returns 429 without fetching.
- After a successful import, no activity row, post, option, or transient other than the rate limiter's exists.
- A mocked response never echoes fetched HTML or resolver details in the JSON body.

**Verification:** REST tests pass, and the README lists the endpoint.

### U4. Import control on the New Activity form

**Goal:** Let posters paste a link, run the import, and see filled fields and accessible status per KTD8.

**Requirements:** R1, R2, R7, R9, R12, R13, R15; KTD8.

**Dependencies:** U3.

**Files:**
- Modify `includes/class-orbit-shortcodes.php` (import region above the manual fields in the `[orbit_new_activity]` form)
- Modify `assets/js/orbit-forms.js` (delegated import handler)
- Modify `orbit.php` (new strings in the `orbitForms.strings` localization block)
- Modify `assets/css/orbit.css` (import region and status styling)

**Approach:**
1. Render the import field, a `type="button"` Import button, and a persistent status region with `role="status"` and `aria-live="polite"`, labelled for screen readers.
2. In the JavaScript, handle the button click and Enter in the import field with `preventDefault`, guard against double runs, and call the endpoint through the existing `apiRequest` with a 12-second client timeout, above the server's 8-second budget.
3. On response, fill only fields that are empty at that moment (`orbit-title`, `orbit-description`, `orbit-url`, `orbit-location-name`, `orbit-location-address`, `orbit-date-time`) and never touch tier, audience, visibility, or the approximate-date option.
4. Write a status message from the reason code and notes, naming what was filled, what was left as typed because it already had text (including the Link field), and what to fill by hand. When every returned field was already filled, say that nothing changed. Show a friendly message for 429, timeouts, and network errors.

**Patterns to follow:** `apiRequest` timeout handling and the `data-orbit-in-flight` guard in `assets/js/orbit-forms.js`; field markup and help-text helpers in the New Activity form.

**Test expectation:** none in PHPUnit — the repo has no JavaScript test harness. Behavior is proven by the manual browser checks in the Verification Contract.

**Verification:** Manual checks M1–M9 pass on the local site at desktop and mobile widths.

---

## Verification Contract

| Check | How | Proves |
|---|---|---|
| PHPUnit suite | `vendor/bin/phpunit` from the plugin root, with a local `tests/wp-tests-config.php` pointing at the Local by Flywheel MySQL socket | U1–U3 scenarios and no regressions in existing tests |
| PHP syntax | `php -l` on each new or changed PHP file | Files load on PHP 8.0+ |
| M1. Luma happy path | On `/new-activity/` as a poster, import a public Luma event link | AE1, AE2: fields fill, tier unchanged, nothing posted |
| M2. Enter key | Press Enter in the import field | AE7: import runs; no activity is created and no notification is queued |
| M3. Fill-only-empty | Type a title, then import | AE6: typed title kept |
| M4. Unreadable page | Import a plain venue page and an Eventship link | AE3: link and any title filled, message names fields to fill |
| M5. Unsafe link | Import `http://localhost/` and `http://169.254.169.254/` | AE5: Link field unchanged, message shown |
| M8. Real pinning | With cURL verbose logging on, import a public event link | The connection goes to the vetted address with no proxy, on the real cURL transport (KTD2, KTD3) |
| M9. Second import | Import link A, then link B | AE6: the message names the title and Link field kept from link A |
| M6. Screen reader status | With VoiceOver, import any link | Status message is announced |
| M7. Mobile width | Repeat M1 at a 375 px viewport | R2: same behavior on a phone-sized screen |

---

## Definition of Done

- U1–U4 are implemented, and every listed test scenario exists and passes.
- Manual checks M1–M9 pass, and any check that could not run is named in the PR description.
- No code path creates or modifies an activity, option, post, or transient during import other than the rate-limiter counter.
- `README.md` documents the new endpoint.
- Abandoned experiments, debug output, and unused helpers are removed from the diff.
- Work is on a feature branch and opened as one PR. Nothing is committed to `main`.

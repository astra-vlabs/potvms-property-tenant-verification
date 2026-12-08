# POTVMS design system

Its foundation is `DESIGN.md` (Uber-inspired). This document records the decisions that turn the brief into rules. Every page follows it. The living reference is the gallery at `/_design` (development only; `?only=workspace`, `?only=charts` … renders one section).

## 1. Principles

- **Black and white first, flag colours as accents.** Pure black `#000` ink sits on a pure white canvas. The Zimbabwe flag colours (green, gold, red and black) are **accents used with restraint**:
  - a status;
  - one highlighted number;
  - the brand stripe;
  - small solid shapes in an illustration.

  A page should read as roughly 90% black and white. **Blue is never UI chrome**: it exists only as chart series 2. Informational badges and alerts are neutral (ink on paper, a hairline).
- **No gradients, ever.** Depth comes from solid colour blocks, 1px hairlines, whisper shadows (`--shadow-1`), whitespace, type weight and illustration. `linear-gradient`, `radial-gradient` and `conic-gradient` are forbidden in CSS and in SVG. Scroll cues are solid too (a visible scrollbar and a hairline edge, never a fade).
- **Pill shapes for everything interactive.** Buttons, chips, nav items and badges all use `--r-pill`. Cards use 8px corners (`--r-md`), featured panels 12px (`--r-lg`), hero panels 20px (`--r-xl`). A keyboard-focused pill stays a pill: the only link radius rule is the zero-specificity `:where(a:focus-visible)`.
- **Manrope everywhere**, as a self-hosted variable font (200–800).
  - Headlines are bold (700–800) with tight line-height, and oversized on marketing surfaces.
  - Body text is 450, UI labels 550–650.
  - Only the largest headings get negative tracking. There is no uppercase and no decorative type.
  - Codes and identifiers (`code`, `.mono`, `.ref`, action codes, dockets) are Manrope too: semibold, tabular figures, slashed zero. True fixed-width type is kept only for `.token-box`, where the grid of characters matters.
- **Uber density inside the app, Tesla/Apple calm on public pages.** Workspaces are compact and information-dense, with one focal block per dashboard (§8). The landing page is spacious and story-driven.
- **CSP is strict: `style-src 'self'` and `script-src 'self'`.** So there are no `style=""` attributes and no inline `<script>`. All geometry that depends on data (chart bars, meters) is drawn as SVG attributes, never as inline CSS widths.
- **Accessibility is part of the look.**
  - **Focus** (`--focus-ring`) is a 2px paper gap, a **2px ink ring** and a 3px flag-gold halo. The ink ring carries WCAG 1.4.11 contrast on every light surface (21:1 on paper, 19.4:1 on canvas, 18.3:1 on chip); the gap keeps it visible around black buttons; gold alone (1.45:1 on white) never carries it. Inside black surfaces (`.footer`, `.card-ink`, `.section-ink`, `.focus-panel-ink`, `.ds-panel-ink`) the ring is redefined to `--focus-ring-on-dark`: an ink gap and a gold ring, 14.5:1 on black. Chart data points take a 2px ink outline.
  - Every colour meaning is paired with an icon and a label.
  - Motion respects `prefers-reduced-motion`, runs on screen only, and has a safety net (§4). Printing always shows the final state: charts, meters and drawings are revealed on `beforeprint`, and their pending state is screen-only.
  - Nothing is hidden until JavaScript runs.
  - Focus order is markup order: CSS never reorders controls (`order`). Where the primary goes follows the group's alignment (§8 "Action order"): last in a right-aligned group (page and section headers, toolbars), first in a left-aligned row (heroes, focus panels, records, forms).
  - The open mobile menu is the whole page for a keyboard or a screen reader: everything it covers is `inert` until it closes, focus moves to the first menu link, and Escape returns it to the toggle.
  - Touch screens (`pointer: coarse`) get 44px targets on small buttons, chips, menu links, section links, footer links, checkbox rows and "View as table".
  - Exactly one `aria-current="page"` per page: the breadcrumb's last item. A sidebar item for a deeper page (a person, a record) and the current filter chip or period preset say `aria-current="true"`.

## 2. Tokens

`public/assets/css/tokens.css` holds every colour, size, radius, shadow and duration. Other stylesheets reference only `var(--…)`; they never write a hex. The two exceptions render outside the browser: the certificate PDF (`app/Views/pdf/certificate.php`, dompdf cannot read `tokens.css`) and the HTML email (`Mailer`, email clients need inline styles). Both write the token values out (`--zw-green`, `--ink`, `--canvas`, `--line`, `--line-strong`, `--text-body`, `--text-muted`; the PDF's house mark, an SVG data URI dompdf draws, adds `--zw-gold` and `--zw-red` for its stripe), named in a comment beside them. Change them together with the tokens, so the downloaded certificate matches the one drawn on the landing page and a message looks like the site.

| Role | Token | Value | Notes |
|---|---|---|---|
| Ink | `--ink` | `#000000` | text, primary buttons, footer |
| Ink hover | `--ink-hover` | `#2e2e2e` | primary button hover (13.6:1) |
| Ink raised / lift | `--ink-raised`, `--ink-lift` | `#1f1f1f`, `#3d3d3d` | planes on black (illustration grounds, secondary buttons on ink) |
| Line on ink | `--on-ink-line` | `#292929` | hairlines and underlines on black |
| Paper | `--paper` | `#ffffff` | page and card surface |
| Canvas | `--canvas` | `#f6f6f4` | alternate section plane |
| Body text | `--text-body` | `#4b4b4b` | 8.72:1 |
| Muted text | `--text-muted` | `#6b6b6b` | 5.33:1 (use `#afafaf` only on black) |
| Brand green | `--zw-green` | `#0f7a36` | 5.44:1; success, brand accent |
| Flag gold | `--zw-gold` | `#ffd200` | only as a solid block with **black** text (14.5:1), and the focus halo |
| Gold hover | `--gold-hover` | `#e0b900` | hover of gold buttons (black text 11.1:1) |
| Deep gold | `--zw-gold-deep` | `#b07f00` | gold for marks and lines on white (3.57:1) |
| Flag red | `--zw-red` | `#c8102e` | 5.88:1; danger, critical |
| Tints | `--zw-*-soft` | solid | badge and alert surfaces |
| Layout | `--stripe-h`, `--header-h` | 4px, top bar + stripe | the sticky header's height |
| Meter track | `--chart-track` | `#ebebe8` | the unfilled track of a plain (ink) meter |

**Brand stripe.** Four solid segments in the order green, gold, red, black: the flag's colours as hard-edged blocks. It is the signature, so it is rationed. Every page already carries it **twice**, in the logo mark and in the 4px rule under the top bar, and those count. On top of them a page may show it at most once more:
- **guest pages:** one `.eyebrow` marker (every other eyebrow is `.eyebrow-plain`; error pages use none);
- **the landing page:** the home in the hero art stands on it (`.il-flag`), so the page's eyebrows drop their markers (`body:has(.il-flag)`);
- **workspaces:** never. Every eyebrow in a signed-in page is plain, whatever its markup (`body:not(.is-guest) .eyebrow`).

Never use it as a background pattern, a breadcrumb marker or a divider.

## 3. Data visualisation

The method is the dataviz skill (`~/.claude` bundled): pick the form first, colour last, **validate, don't eyeball**.

**Categorical, fixed order, never cycled:**

| Slot | Hue | Colour | Token |
|---|---|---|---|
| 1 | green | `#1a8a3a` | `--series-1` |
| 2 | blue | `#2f5fd0` | `--series-2` |
| 3 | gold | `#b07f00` | `--series-3` |
| 4 | red | `#c8102e` | `--series-4` |
| 5 | violet | `#7a4fc8` | `--series-5` |

The de-emphasis ("Other") colour is `--series-other` `#a3a3a0`.

Validator results on `#ffffff` for the adjacent pairlist: lightness band PASS, chroma PASS, worst CVD ΔE 9.7 (red↔gold, deutan) PASS, normal-vision ΔE 20.4 PASS, all slots ≥ 3:1 contrast. Green must never sit next to red: that ordering FAILED at CVD ΔE 2.5. **All-pairs forms** (scatter, maps, small multiples) are capped at **2 series** (green, blue); gold↔green is 3.0 under protan. Leaving green out lifts the cap to three: slots 2–4 (blue, gold, red) pass `--pairs all` (worst CVD ΔE 9.7 red↔gold, normal-vision 20.4), which is what the attestation network's three edge types use (`docs/CHAIN-NETWORK.md` §4).

**Ordinal and sequential (magnitude, ordered tiers).** Use the green ramp `--ramp-1…5`: `#6fbf82 #3fa35a #1a8a3a #136b2c #0d4d20`. It is validated `--ordinal`: monotone, ΔL ≥ 0.06, light end 2.22:1.

**The calendar heatmap** (`Chart::calendar`) quantises days into those five steps and draws a day with none in `--chart-grid` (`#ececea`). Validated (September 2026): the five steps `--ordinal` **PASS** (monotone, every gap ≥ 0.06, light end 2.22:1, hue spread 3°). The zero tone sits outside the ramp on purpose: like the near-zero step of a sequential scale it recedes toward the surface (1.18:1, so `--ordinal` over all six reports the light end and the hue spread, by design); against step 1 it separates by **ΔE 23.6** (normal vision) and **19.1** (protan), and the key, the readout and the table carry every value.

**Status (reserved meaning; always icon and label).** Re-stepped (September 2026) into the flag families, so a panel never shows three unrelated greens: good sits on the brand-green hue (OKLCH h 149°, the same hue as `--zw-green`, `--series-1` and the ramp, at its own lightness step), warning is a deeper gold, serious a vermilion, critical the flag's deep red (`--zw-red-ink`).

| Status | Colour | On white | OKLCH L / C / h |
|---|---|---|---|
| good | `#2e9b4d` | 3.55:1 | 0.610 / 0.151 / 149° |
| warning | `#deac22` | 2.09:1 | 0.770 / 0.150 / 86° |
| serious | `#e05d3d` | 3.62:1 | 0.640 / 0.171 / 35° |
| critical | `#9e0c24` | 8.29:1 | 0.450 / 0.170 / 20° |

Validator (`validate_palette.js "#2e9b4d,#deac22,#e05d3d,#9e0c24" --mode light --surface "#ffffff"`, the order they stack in): lightness band **PASS**, chroma **PASS**, worst adjacent CVD **ΔE 11.4** (good↔warning, protan) **PASS**, normal-vision **ΔE 19.1** (serious↔warning) **PASS**, contrast **WARN** for warning (2.09:1), relieved by the status glyph and label and the table view. The three failure statuses alone (warning, serious, critical) pass with worst CVD ΔE 13.2. The previous set (`#0ca30c #fab219 #ec835a #d03b3b`) failed the band (warning L 0.811) and the normal-vision floor (13.6). Good sits ΔE 5.4 from `--series-1` and 10.3 from `--zw-green`: one family, distinct steps; status and categorical still never share a chart.

Use status colours when a series *means* good or bad, such as verification outcomes or certificate states. Use categorical colours when a series is only an identity. Never mix the two in one chart. **Never two different greens in one panel**: a plain meter is ink on `--chart-track`, not slot 1.

**One outcome, one colour: the badge decides.** A status wears the same meaning in a chart as in the pill beside it, so a series' `status` is never chosen by hand: `chart_status($domain, $status)` (`app/Core/helpers.php`) derives it from `status_tone()`, the one badge map.

| Badge tone (`status_badge`) | Chart status (`chart_status`) | Mark | Glyph |
|---|---|---|---|
| success (green pill) | `good` | `#2e9b4d` | check |
| warning (gold pill) | `warning` | `#deac22` | triangle |
| danger (red pill) | `critical` | `#9e0c24` | cross |
| info, muted (neutral pill) | `none` | `--series-other` grey | rounded square |
| (no pill) | `serious` | `#e05d3d` | diamond |

So "No match" is grey in a chart because it is a grey pill (a neutral fact: no such certificate), a rejected tenancy is grey, a disputed tenancy is red everywhere (never a gold triangle), a revoked certificate is red and an expired one gold. `serious` is never derived from a badge; it is kept for a series that has no pill of its own. **"Not verified" is folded with "No match"** into one neutral series, **"No match or not confirmed"**, on dashboards and reports alike (both are neutral pills; two greys in one stack could not be told apart).

**Periods still in progress.** A month, week or day to date is not a drop. `'partial' => true` (the last point) or `'partialFrom' => i` marks it on `line`, `bars`, `stacked`, `sparkline` and `statTile`: a bar or segment becomes a lighter step of its own colour with an outline in the full colour, a line's last segment is lighter and ends in a hollow ring, a legend key "To date" explains it, and the tooltip, the table cell and the `<desc>` say "(to date)". The lighter tone never carries the meaning alone.

**Report periods.** Report presets cover whole days ending yesterday, the same window the dashboards use; "Include today so far" is an explicit switch, and then the comparison period is cut at the same clock time. Bucketed report charts use whole 7-day or 28-day windows ending on the range's last day (`ReportPeriods`); a leading remainder shorter than a window is left out and the subtitle says "whole weeks only". They pass `tipLabels` from `ReportPeriods::tips()` (the exact days, e.g. "18 – 24 Sep"), and `partial` when the range includes today, so the running bucket reads "(to date)". Dashboards' weekly charts instead use complete Monday-to-Sunday weeks, labelled "Week of 7 Sep".

**Big saturated blocks.** Saturated fills are for thin marks. When one outcome dwarfs the rest (verified checks are ~90%), chart the part worth reading (the checks that did *not* verify) and put the dominant share in the caption's `summary`.

**Choosing a chart form:**

| Data | Form |
|---|---|
| One headline number | hero figure (≥ 48px, Manrope, proportional figures), or `.focus-figure` in a focus panel |
| A few KPIs | stat tiles in a `.kpi-row` (label, value, optional delta and 12-point sparkline) |
| A ratio against a limit | meter (ink on a neutral track; status colours on a same-hue track) |
| Trend | 2px line with an optional 10% wash for a single series |
| Magnitude by nominal category | single-hue bars (slot 1) |
| Part-to-whole | stacked bar (a donut is deprioritised) |
| A few series compared category by category | grouped columns (`Chart::grouped`, 2–4 series) |
| Activity per day over weeks or months | calendar heatmap (`Chart::calendar`, the ordinal ramp) |
| Units in states, grouped (a portfolio's units) | unit matrix (`Chart::waffle`) |
| Windows in time against today (access grants, tenancies) | timeline (`Chart::timeline`) |
| Sizes (storage, files) | bars with `'format' => 'bytes'` |

Never use a dual axis.

**Mark rules:**
- Bars are ≤ 24px thick, with a 4px rounded data-end and a square baseline.
- There is a 2px surface gap between touching marks.
- Markers are ≥ 8px with a 2px surface ring.
- Gridlines are solid 1px hairlines, never dashed.
- Text uses text tokens, never the series colour.
- A legend appears for ≥ 2 series, and direct labels are selective: a stacked row labels only its largest segment.
- Every chart has a table view (`<details>`), and hover or focus tooltips never gate a value.

Charts are rendered server-side by `App\Core\Chart` as inline SVG, which is CSP-safe and works without JavaScript. `public/assets/js/charts.js` adds the tooltip layer.

## 4. Illustration system

There are custom minimal SVGs in `app/Views/illustrations/*.php`, rendered with `illustration('name', ['title' => …, 'class' => …, 'animate' => bool])`. Without a title a drawing is decorative (`aria-hidden`); with one it is `role="img"`. Sizes: hero 640×480 (`.il-hero`, capped at 760px), spot 320×240 (`.il-spot`, 440px), small 240×180 (`.il-small`, 320px). A container that shows a drawing larger than its cap thins the line with `--il-sw` (the error page shows the 240×180 art at 440px with `--il-sw: 1.1px`).

**The shared grammar** keeps every illustration looking like one family:
- **Strokes.** A 2px stroke in `--ink` with round caps and joins; nothing thinner, nothing heavier (the hero phone is a 2px line with a solid notch, not a heavy frame). Corners use a 4px or 8px radius in steps of 8. Geometry sits on a 4px grid.
- **Fills.** Fills are flat: `--paper` for objects, `--canvas` for grounds and shadows-as-planes, and **one or two** flag accents per illustration as small solid shapes.
- **The ownable move.** Where the story's home stands (`hero-verify`, `step-register-property`), it stands on the four-colour brand stripe, echoing the logo's house on its stripe. That is the one sanctioned stripe on those surfaces; role and feature art keep a plain ground line.
- **Nothing extra.** No gradients, shadows, 3D, people with faces, or clip-art.
- **Motifs.** A house outline; a document or certificate card with text lines; a QR block; a check-in-circle; a shield; a magnifier; a map pin; an institution (columns); two linked nodes (the landlord↔tenant handshake); a phone; a clock (waiting, expired); an upload tray; a ledger with a padlock; sliders and a gear.
- **One subject, one drawing.** A page never repeats the landing's art for a workspace subject. The workspace set: `id-upload` (an identity copy waiting for its check), `certificate-valid` / `certificate-expired` / `certificate-revoked` (the three certificate states), `portfolio-occupancy` (a landlord's properties, occupied windows filled), `ledger-audit` (the append-only audit trail), `controls-settings` (settings) and `empty-documents`.
- **Ground.** Every drawing's first two shapes are its tile (`.il-canvas`) and the paper grid cut into it (`.il-grid`). `illustration('name', ['ground' => …])` picks `grid` (the public story), `plain` (a flat tile) or `none` (objects and shade planes only). **Workspaces default to `plain`** (`.has-nav`), so a dashboard of drawings never reads as one repeated grid-paper tile.
- **Placement.** In a `.record-hero` the drawing stands on the panel's lower edge (its ground meets the edge) instead of floating in its column, and on phones it is dropped (the record comes first) unless the view keeps it. In a stacked `.focus-panel` the drawing is cropped to its subject: the empty viewBox margin above the objects and below the ground is cut (negative margins, a share of the drawing's width), so the phone panel is copy then art, not copy, air, art, air.
- **Colour classes** (inside the SVG only): `.il-stroke`, `.il-paper`, `.il-canvas`, `.il-shade`, `.il-ink`, `.il-white`, `.il-fill-paper`, `.il-green`, `.il-gold`, `.il-red`, `.il-grid`; stroke variants `.il-stroke-paper`, `-knock`, `-ink`, `-green`, `-red`, `-gold`, `-mute`; text bars `.il-text`, `.il-text-ink`, `.il-text-lg`.
- **Surfaces.** Grounds step one tone deeper on canvas containers (`.section-canvas`, `.card-canvas`, `.focus-panel-canvas`, `.empty-state`, `.error-art`, `.auth-split-panel`, guest content, `.il-on-canvas`), return to canvas where that plane was dropped for paper (`.card .empty-state`, `.empty-state-compact`, the guest `.error-art` frame, `.focus-panel`, `.record-hero`), and invert to paper lines on black inside `.section-ink`, `.card-ink`, `.focus-panel-ink`, `.ds-panel-ink` or with `.il-on-ink`.
- **Motion.** Progressive enhancement, **screen only** (`@media screen and (prefers-reduced-motion: no-preference)`):
  - `.il-draw` paths draw in when the illustration scrolls into view;
  - `.il-fade` / `.il-pop` follow (stagger `.il-d1`–`.il-d4`);
  - `.il-float` groups drift ±4px;
  - `.il-shift` moves 4px on hover of the parent card, link or `.il-hover`.

  Safety net: `app.js` reveals every drawing after 2.5s whether or not the observer fired, and again on `beforeprint`; print always shows the finished drawing. All motion is off under reduced motion.
- **The story sequence.** The landing page follows Problem (the paper affidavit) → Solution (the digital certificate) → Process (the four steps) → Result (verified in seconds).

## 5. Icons

`public/assets/icons.svg` is a hand-drawn sprite, rendered with `icon('name', 'class', ?label)`.
- It uses a 24×24 grid, 1.75px stroke, round caps and joins, and `currentColor`.
- There are no emoji anywhere.
- Icons are 1.25em by default; use `.icon-sm`, `.icon-lg` or `.icon-xl` for other sizes.
- An icon that carries meaning on its own gets a label.

## 6. Visual QA

Look at every page you change, at desktop **and** at a true phone width:

```bash
php bin/snapshot.php --path=/admin --as=admin@potvms.test --name=admin --width=1440 --height=2000    # desktop
php bin/snapshot.php --path=/admin --as=admin@potvms.test --name=admin-m --width=390 --height=2600    # true 390px
php bin/snapshot.php "--path=/_design?only=workspace" --as=guest --name=ws --width=390 --height=9000  # one gallery section
```

Then Read `storage/snapshots/<name>.png`. Seeded accounts are in `database/seeds/00_base.php`, and guest pages use `--as=guest`.

How the tool works:
- `--wait` is the virtual time before the capture, **2500ms by default**, so illustrations have drawn in and charts have risen.
- Headless Chrome will not make a window narrower than about 500px. For any `--width` below 600, the tool renders the page inside an `<iframe>` of exactly that width in a harness page (`<name>-frame.html`) on a 600px window, and crops the PNG back to `--width`. Media queries, container queries and `scrollWidth` all see the true phone width.
- Headless Chrome does not advance CSS animations inside an iframe, so framed captures run with `--force-prefers-reduced-motion`: every drawing, chart and meter renders in its final state. Pass `--still` to do the same for any capture (use it for very tall pages, where virtual time can freeze a reveal mid-way).
- `/_design?only=<section id>` renders one gallery section (e.g. `workspace`, `charts`, `illustrations`), which keeps phone captures short.
- **Tall pages.** Headless Chrome renders a window taller than its texture limit wrongly and says nothing (at 768×8600 the page lost its gutters and its headings shrank), so the tool **refuses `--height` above 8000**. Capture a long page in slices: `--height=4000 --offset=0`, then `--offset=4000` (each slice is the page shifted up inside a harness page: a true render, in its final state).
- **`--qa`** checks the layout instead of trusting the eye, and exits 1 on a failure: the page must not scroll sideways (`scrollWidth` ≤ the viewport width), and every chart's keyboard readout (its first and last point on screen focused in turn, in every `.chart-hits` or `[data-hits]` layer) must sit inside that chart. `bin/snapshot-qa.js` holds the checks; the virtual-time budget grows with the number of chart layers on the page. The QA copy always runs in an iframe of exactly `--width` (with `--dump-dom` a headless window loses about 18px to chrome, so a 768 window measured 750), and it also prints the page height, handy for sizing a capture. Screenshots are unaffected: `--screenshot` lays out at the true `--width`.
- **`--print`** prints the page with the print stylesheet to `<name>.pdf` (charts, meters and drawings must print in their final state).

**Release gate (visual).** Before a UI change ships, alongside the code gate (lint → phpcs → phpunit → smoke test), run **`--qa` at 320, 390, 768, 1024 and 1440** on every page it touches (a foundation change: `/_design?only=charts`, `?only=stage` and `?only=workspace` too). Every run must report no sideways scroll and no readout outside its chart.

```bash
for w in 320 390 768 1024 1440; do php bin/snapshot.php --path=/tenant --as=tendai@potvms.test --width=$w --qa; done
```

Check each screenshot for the following:
- alignment to the 8px grid, and to the container edge (the guest top bar, content, split sign-in form and footer share one left edge);
- one clear focal point per view;
- no orphaned or overflowing text, and no half-empty rows of tiles;
- consistent radii;
- no gradients;
- colour below about 10% of the surface;
- a phone layout that does not scroll horizontally at 320px and up (tables stack, matrices scroll inside their card with a cue); `--qa` measures it.

## 7. Chart API

`App\Core\Chart` is a final class of static builders. Each returns an HTML string that a view echoes as-is, so views never build chart markup themselves. The builders escape every string with `e()`, colour marks only through classes, and draw geometry only as SVG attributes, so the output is CSP-safe and works without JavaScript. `public/assets/css/charts.css` styles the charts from tokens (the stat tile is styled with the app's `.stat` family in `app.css` §9), and `public/assets/js/charts.js` adds the tooltip layer. The gallery at `/_design#charts` (`app/Views/design/charts.php`) shows every builder with realistic POTVMS data.

```php
use App\Core\Chart;

<?= Chart::hero('Verifications, last 30 days', 11911, 'Across 38 institutions', ['delta' => 8.2, 'deltaGood' => true]) ?>
<?= Chart::statTile('Identity checks waiting', 37, ['delta' => 9, 'deltaSuffix' => '', 'deltaGood' => false,
    'hint' => 'since yesterday', 'spark' => $last12, 'href' => url('/admin/identity'), 'attention' => true]) ?>
<?= Chart::line('Verifications per day', $days, [['name' => 'Verifications', 'values' => $counts]], ['subtitle' => 'Last 30 days', 'panel' => true]) ?>
<?= Chart::bars('Tenancies by status', ['Active' => 1842, 'Ended' => 1106]) ?>
<?= Chart::stacked('Checks that did not verify, by week', $weeks, [
    ['name' => 'Certificate expired', 'status' => chart_status('outcome', 'certificate_expired'), 'values' => $expired],
    ['name' => 'No match', 'status' => chart_status('outcome', 'no_match'), 'values' => $miss],
], ['status' => true, 'summary' => ['value' => '89%', 'label' => 'verified, latest week']]) ?>
<?= Chart::meter('Occupancy across managed units', 412, 474, ['unit' => 'units']) ?>
<?= Chart::sparkline($values) ?>
```

**Builders.**

| Builder | Use it for | Key options |
|---|---|---|
| `hero(label, value, sub, opts)` | the one headline number per view (≥ 48px, full figure) | `suffix`, `delta`, `deltaGood` |
| `statTile(label, value, opts)` | a KPI in a `.kpi-row`; the value is compacted (1,284 / 12.9K) | `delta`, `deltaGood`, `deltaSuffix` (default `%`), `hint`, `spark` (the last `sparkPoints` values, default 12), `partial`, `href`, `suffix`, `format`, `zero`, `attention` (`icon` is accepted and ignored) |
| `line(title, labels, series, opts)` | trend over time, 1–4 series | `yMin`, `yMax`, `area` (default: on for one series), `partial`, `partialFrom`, `tipLabels` |
| `bars(title, rows, opts)` | magnitude by nominal category, one series in slot 1 | `orientation` (`auto`, `vertical` or `horizontal`), `emphasis` (index), `slot`, `valueLabel`, `yMax`, `partial`, `partialFrom`, `tipLabels` |
| `stacked(title, categories, series, opts)` | part-to-whole and outcome breakdowns, up to 6 series | `status`, `percent`, `orientation`, `labels` (`largest` default, or `all`), `yMax`, `partial`, `partialFrom`, `tipLabels` |
| `meter(label, value, max, opts)` | a ratio against a limit, with `role="meter"` | `status`, `statusLabel`, `slot`, `unit`, `hint`, `valueText` (a headline such as "85 days" in place of the percentage) |
| `sparkline(values, opts)` | a trend inline; decorative unless `label` is given | `label`, `height`, `class`, `partial`, `partialFrom` |
| `grouped(title, categories, series, opts)` | a few series compared category by category (2–4 series, side by side) | `status`, `yMax`, `partial`, `partialFrom`, `tipLabels` |
| `calendar(title, daily, opts)` | daily activity over weeks or months: a calendar heatmap; with `states`, a state per day (status mode) | `end`, `includeToday`, `today`, `weeks`, `unit`, `unitOne`, `thresholds`, `valueLabel`; status mode: `states`, `none`, `facts`, `recordedLabel` |
| `waffle(title, groups, opts)` | units in states, grouped (a portfolio's units, occupied or vacant): a unit matrix | `states`, `columns`, `sort`, `unit`, `unitOne`, `groupLabel` |
| `timeline(title, rows, opts)` | windows in time against today (access grants, tenancies, validity): a Gantt-style timeline | `from`, `to`, `today`, `domain`, `xLabel` |
| `pyramid(title, bands, left, right, opts)` | two groups by band, growing out from a centre rule (the analytics age pyramid: POTVMS records no gender, so the sides are relationship groups) | `missing`, `xLabel`; slots 1 and 2 |
| `heatTable(title, columns, rows, opts)` | areas × measures (the analytics heat tables): figures in ink beside a 12px swatch of the ordinal ramp scaled within each column; a suppressed cell has no swatch and reads "<5" | per column `format`, `decimals`, `suffix`, `missing`, `missingLabel`, `shade`; per row `href` (drill-down), `current` (the selected area: a rule on its header), `notes` (`secondary` reads "hidden": held back to protect a smaller group, keyed in the legend; `missing` / `none` read "–"); `rowHeader`, `keyNote` |

**The stat tile is the app's one stat family.** `Chart::statTile()` emits exactly the markup a hand-written tile uses (app.css §9), so a dashboard never mixes two tile styles:

```html
<div class="stat [is-zero|is-attention]">
  <div class="stat-label"><a href="/admin/identity">Identity checks waiting</a></div>   <!-- or <span> -->
  <div class="stat-figure">                                                              <!-- only with a sparkline -->
    <div class="stat-value"><data value="37">37</data><span class="stat-unit">s</span></div>
    <svg class="chart-spark stat-trend">…</svg>
  </div>
  <div class="stat-meta"><span class="chart-delta is-up is-bad">…+9</span><span class="stat-hint">since yesterday</span></div>
</div>
```

- **One anatomy on every dashboard**: the label row (with the link arrow only when the tile is a link, and never a decorative icon chip), the figure, then exactly **one sub-line** (the delta pill and the hint), which `statTile()` always emits, empty when there is nothing to say, so every tile reserves it. A **sparkline is for every tile in a row or for none**: in a row where only some tiles carry one, `app.js` marks the row (`.has-mixed-trends`) and the trends are dropped. With `href` the whole tile is the link (ink border and an arrow on hover). `icon` is ignored (the old `.stat-icon` chip is retired).
- `is-zero` is automatic when the value is numerically 0 (a muted, lighter figure: nothing is waiting); `'zero' => false` keeps a zero at full weight.
- `'attention' => true` makes an ink tile for the one queue that needs action now. It is ignored while the tile is zero. Use it on at most one tile per view.
- Hand-written tiles use the same classes: `.stat-delta` with `.is-good` / `.is-bad` (legacy `.is-up` / `.is-down` read as good / bad), `.stat-meta` after the value, `.stat-ink` for a highlighted figure.

**Meters.** A plain meter is ink on `--chart-track` (`.mk-ink`); `status` colours the fill by severity on a lighter track of its own hue and adds the status glyph and label; `slot` draws a categorical series colour only when the meter *is* a series.

- **Suppressed figures (analytics).** `'missing' => 'Fewer than 5'` on `line`, `bars`, `grouped` and `pyramid` makes a null value read those words in the readout, the row cap and the table view instead of "—"; such a value is never drawn (a suppressed cell is never a zero bar). The insight dashboards (`app/Views/insights/*`, `workspace.css` §F `ws-an-*`) always pass it.
- **Options every chart takes:** `subtitle`, `format` (`number`, `percent`, `compact` or `bytes`), `suffix`, `decimals`, `height` (plot height in px, snapped to 8), `xLabel` (the first column heading of the table view; a week unit such as "Week starting" also prefixes every readout: "Week starting 14 Sep"), `tipLabels` (full readout labels per point, e.g. "Tue 22 Sep" for a weekday-seasonal daily series), `partial` / `partialFrom` (a period still in progress, §3), `empty` (the empty-state message), `summary` (`['value' => …, 'label' => …]`, a figure at the top right of the caption), `heading` (`h2`, `h3` or `h4` for the title element), `panel` (card chrome), `id` and `class`.
- **Series** are `[['name' => …, 'values' => [...], 'slot' => 1–5 | 'other'], …]` or `['Name' => [...], …]`. A `null` value is a gap: lines break there and the table shows "—".
- **Rows** for bars are `[['label' => …, 'value' => …], …]` or `['Label' => value, …]`.

**Colour follows the entity.** Slots are assigned in order (1–5) unless a series names its own `slot`, so pass a fixed `slot` whenever a filter can remove a series; that way the survivors keep their colour. With `'status' => true`, each series gives a `status` (`good`, `warning`, `serious` or `critical`), and the legend shows a status glyph beside the name. Its shape is a check, triangle, diamond or cross, so colour never carries the meaning alone. Do not mix status and categorical series in one chart. A line chart refuses a fifth series, and a stacked chart refuses a seventh: fold the tail into "Other" (`'slot' => 'other'`).

**What every chart contains.**
- A `<figure class="chart">` holds everything.
- The `<figcaption>` carries the title, the optional subtitle and the optional summary.
- A legend appears only for two or more series: line keys for lines, rounded squares for bars and stacks.
- The drawing is one `<svg role="img" aria-labelledby="{id}-t {id}-d">`. Its generated `<desc>` states the range, the latest value and the extremes; ties are said as ties ("All 3 categories at 2.", "Highest: A and B, tied at 5.", "4 categories tied at 5."), never one category as both highest and lowest; a partial period is named.
- The table view is `<details class="chart-table"><summary>View as table</summary>…</details>`.
- The pointer and keyboard targets sit in a transparent overlay, `<svg class="chart-hits" role="group">`. They are kept out of the image so that assistive technology still reads the drawing as one image. Each target is a `.chart-hit` with `tabindex="0"`, `role="img"`, an `aria-label`, `data-label`, `data-value`, `data-tip` and `data-rows` (JSON for the multi-series readout), and it is at least 24px. Each drawn mark also carries `data-i`, `data-label`, `data-value` and `data-tip`. A focused target draws a 2px ink outline.
- Empty data renders the `empty-chart` illustration and the message (no second plane inside a `panel`). It never renders an axis.

**Mark rules as built.**
- Vertical bars and stacked columns are paths: square at the baseline, with a 4px arc at the data end.
- Horizontal bars are the same path, drawn back from the tip and clipped square at the baseline by a percentage-wide `<svg>`.
- Thickness is `min(24px, 60% of the band)` on the narrowest tier. The leftover band is air.
- Stacked segments stop 2px short of the next segment. In horizontal rows, a 2px surface-coloured gap marks each boundary, and only the largest segment of each row carries a direct label (`'labels' => 'all'` labels every segment that fits). A row with a single non-zero segment prints its value **once**, at the tip (an in-segment label would repeat the total), unless the row shows shares of 100%.
- Row labels over horizontal bars and stacks are shortened only where the card is narrow: a long label is emitted once per distinct truncation, each tagged with the width tiers it fits (`.chart-tiered .lt-n … .lt-w`), so a wide card shows it whole. The hit's `aria-label`, the readout and the table always carry it in full.
- Lines are 2px with round joins, drawn with `vector-effect="non-scaling-stroke"`. A single series gets a 10% wash.
- End dots are 8px with a 2px surface ring.
- Gridlines are solid 1px hairlines, and ticks are clean steps of 1, 2, 2.5 or 5 × 10ⁿ with thousands separators.
- Direct labels sit at line ends and are dropped when two ends come within 16px of each other. Values sit at bar tips, or on column caps when every cap fits; otherwise the chart shows a y-axis.

**Responsive geometry.**
- Horizontal positions are percentages of the plot, and vertical positions are pixels. The axes live in the SVG's CSS padding: `.pl-N` and `.pr-N` are N × 8px and come from the server.
- As a result, text, strokes, dots and bar thickness keep their true sizes at every width. A viewBox that scales would shrink 12px labels to about 6px on a phone.
- X labels are thinned per width tier. The tiers are narrow, small, medium, large and wide, with container queries on `.chart-body` at 380, 480, 620 and 760px. Thinning is anchored on the latest label.
- Labels inside a segment appear only in the tiers where they fit.
- Below 480px, series names at line ends give way to the legend.

**The tooltip layer (`charts.js`).**
- There is one fixed tooltip. It inserts all text with `textContent`, with the value strong and the label secondary.
- Line charts get a crosshair and a readout of every series, placed beside the crosshair so it never covers the point.
- The readout is **pinned to the data** for pointer, touch and keyboard alike: above a column's top, at a horizontal bar's tip (the value text at the tip, `.chart-rowcap`, is the anchor: the bar's own geometry is drawn back from the tip and cannot be measured), beside a line's crosshair; never under the finger, never over the mark being read, and kept inside the chart's figure (it never drifts over the sidebar or a neighbouring card).
- A stack's readout lists its series in reading order: top-down for a column, left to right (the legend's order) for a row; the total last.
- Bars and stacks dim the other marks while one is active.
- Focus shows the same readout as hover. Each chart has one tab stop, and the arrow keys, Home and End move between points. Escape dismisses the tooltip.
- Lines draw in, bars rise and meters fill once, when the chart scrolls into view. Nothing is hidden when JavaScript is absent, and there is no motion under `prefers-reduced-motion`. The pending state is screen-only (`@media screen`) and everything is revealed on `beforeprint`, so a printed dashboard never shows empty axes or 0-length meters.
- A chart's "View as table" table that is wider than its card scrolls inside it with the solid cue (`[data-overflow]`, a hint above it).

**Signature visuals.** Four builders give a workspace one visual of its own, each with the full contract (figure, caption, one `role="img"` drawing with a generated `<desc>`, a legend where needed, focusable targets with readouts, the table view, the empty state, print and a phone layout). The gallery shows each with sample data at `/_design?only=charts`.

```php
<?= Chart::calendar('Certificate checks per day', $daily /* ['2026-09-24' => 21, …] */, [
    'unit' => 'checks', 'includeToday' => true, 'subtitle' => 'Last 26 weeks', 'panel' => true, 'heading' => 'h2',
]) ?>
<?= Chart::waffle('Units by tenancy state', [
    ['label' => 'Stand 204 Hillside', 'href' => url('/landlord/properties/…'), 'cells' => ['occupied', 'occupied', 'vacant', 'upcoming']],
], ['states' => [
    'occupied' => ['label' => 'Occupied', 'status' => chart_status('tenancy', 'active')],
    'upcoming' => ['label' => 'Tenancy starting soon', 'status' => chart_status('tenancy', 'active'), 'glyph' => 'partial'],
    'vacant' => ['label' => 'Vacant', 'status' => 'none', 'glyph' => 'hollow'],
    'disputed' => ['label' => 'Disputed', 'status' => chart_status('tenancy', 'disputed'), 'glyph' => 'cross'],
], 'groupLabel' => 'Property', 'panel' => true]) ?>
<?= Chart::timeline('Investigative access windows', [
    ['label' => 'ZRP-2026-0014', 'start' => '2026-09-09', 'end' => '2026-10-08', 'status' => 'approved', 'href' => url('/zrp/…'), 'note' => '…'],
], ['domain' => 'zrp', 'xLabel' => 'Request', 'panel' => true]) ?>
<?= Chart::grouped('Checks by institution type', $weeks, [
    ['name' => 'Banks', 'slot' => 1, 'values' => $banks], ['name' => 'Employers', 'slot' => 2, 'values' => $employers],
], ['xLabel' => 'Week starting', 'partial' => true, 'panel' => true]) ?>
```

- **Calendar heatmap.** One 14px square per day on a 16px pitch (the 2px surface gap), Monday to Sunday down, weeks across, the latest week on the right; month names on top, Mon / Wed / Fri on the left. Colour is five quantised steps of the ordinal ramp (§3), a day with none the grid tone. The steps are clean numbers: the largest step *s* (1, 2, 2.5 or 5 × 10ⁿ) with 4*s* below the busiest day, so a busiest day of 21 gives 1–5, 6–10, 11–15, 16–20, 21 or more; five or fewer at most and every count is its own step; `thresholds` (the lower bounds of steps 2–5) shares one scale between calendars. A "Less … More" key shows each step's lower bound (its full range is read to assistive technology), and the takeaway beside the grid gives the busiest day (of days that tie, the latest complete one, which is inside the weeks a phone still draws), the daily average (complete days) and the days with none (under the grid in a container below 700px, as one row of three from 300px); the caption's summary is the total (`'summary' => false` drops it). It ends yesterday by default (`end`); `includeToday` ends it today and draws today's cell as a period to date (a lighter step with its outline), and the readout, the description and the table say "(to date)". **Widths:** cells never scale. The drawing is right-anchored, so a container too narrow for every week keeps the latest ones: a 39- or 53-week calendar drops to the latest 26 weeks below its own width, and any calendar longer than 13 weeks drops to the latest 13 below 446px (a phone); a month name is added to the first week left showing. The table always lists every week (its total, busiest and quietest day). **Targets:** a day is a 16px target (the one exception to the 24px minimum: 371 targets cannot each be 24px), with the keyboard and the table as the equivalents. The tab stop is the latest day; Up and Down move by day, Left and Right by week (`data-grid="7"` on the layer). A cell carries only `data-i`; its hit carries the readout ("Thu 24 Sep · 21 checks"), and charts.js keys the tooltip with the cell's step colour.
- **Status calendar** (`Chart::calendar` with `states`). The same grid, widths, targets and keyboard as the heatmap, but each day carries a categorical **state** instead of a count: the integrity heartbeat on `/admin/chain` and `/admin` (a day is the most serious outcome of that day's integrity runs). `states` maps each key, in legend order, to a `label`, a chart `status` (good, warning, serious, critical, or `none` for the neutral grey; use the badge the state wears elsewhere) and a `glyph` drawn on the square (`check`, `cross`, `dot`, `dash` or `solid`; by default check for good, cross for critical, dash for none, dot otherwise), so colour never works alone. A day is a key, or `['state' => …, 'rows' => […], 'note' => …]` for a richer readout (`['state' => key, 'value' => '1 run']` rows are keyed in that state's colour, `['text' => …]` rows are plain facts); an unknown key is a day without a state, drawn in the grid tone and named by `none` (default "No record"). The legend (above the grid, like every chart's) names every state with its number of days, then the days without one; the takeaway is the latest day with a state and how many have one, or the caller's `facts`; the table lists every week with its days per state and names the days. Status colours are reserved: only states that mean good or bad take them. Validated for the heartbeat (`validate_palette.js "#2e9b4d,#deac22,#9e0c24"`): band, chroma, CVD (worst ΔE 11.4, protan) and normal-vision (22.3) **PASS**, contrast **WARN** for warning (2.09:1), relieved by the glyphs, the legend and the table; the neutral grey of "Chain not read" fails the chroma floor by design (it is the badge map's `none`, told apart by its dash glyph and label).
- **Unit matrix (waffle).** One 14px rounded square per unit, grouped under small labels (a property's name, a link with `href`), each unit coloured by its state; groups flow and wrap with the container (they are HTML, each with its own small SVG). `states` maps each state to `label`, a chart `status` (good, warning, serious, critical or `none`, the neutral grey: pass `chart_status()` so a state wears its pill's colour) or a categorical `slot`, and a `glyph` that marks the unit itself so colour never works alone: `solid` (default), `hollow` (the default for `none`: an empty unit), `partial` (like a period to date: starting soon), `check`, `cross`, `dot` or `dash`. Units sort in state order within a group (`'sort' => false` keeps the caller's order); a state missing from the map counts as "Other". The legend carries every state with its count. The drawing for assistive technology is a visually hidden `svg.chart-sr[role=img]` with the title and description; each group is one focusable target (`.chart-waffle-hit`, in a `[data-hits]` layer) whose readout lists its states and total.
- **Timeline of windows.** One bar per row from its start to its end day (16px, 4px rounded ends) on a shared date axis, label over bar so long references get the full width; a solid "Today" rule; at each bar's end what it means now: "14 days left", "Ends today", "Starts in 3 days" (a window not yet open is drawn lighter with its outline) or "Ended 18 Sep" (`endText` overrides it, and the description then says the same words). Row labels and end texts keep an 8px surface halo, so the Today rule never shows between two glyphs. The axis is `from`–`to`, or the rows' span and today widened to whole weeks; ticks are Mondays up to 70 days, month starts beyond, labels starting at their tick. **Colour** comes from the badge map: pass `domain` and the record status and `chart_status()` derives it while `label()` names it (or give each row a chart `status` and a `statusLabel`); statuses that share a colour share one legend key ("Expired or closed"). The readout gives the window, the status with what it means now, and the row's `note`; the table's first column links each row's `href`.
- **Grouped columns.** 2–4 series side by side in each category, touching bars separated by the 2px surface gap, each ≤ 24px. Bars are sized per width tier and emitted once per distinct thickness (tagged `lt-n … lt-w`, like long row labels), so a wide card gets 24px bars and a phone thin ones that never touch the next group. There is always a y-axis (no cap on every bar); the readout lists every series; a legend always. Use `stacked` when the series add up to a whole.

**Shared scales and sizes.** `'yMax'` on `bars`, `stacked` (not percent) and `grouped` (as on `line`) is a floor for the top of the scale, so small multiples, or a low-volume failure stack beside the checks it came from, share one scale; a value above it still fits. `'format' => 'bytes'` says each value in its own unit on one length scale ("512 B", "1.5 KB", "740 MB", "2.1 GB"; binary steps of 1,024, one decimal below 10), while an axis keeps one unit with clean steps ("0 GB, 0.5 GB … 2 GB"); `Chart::bytes($v, ?$unit)` is public.

**Readout rows.** A row of `data-rows` is `{n, v, c}` (a name, a value, a mark class for the key; a row with no class is the total, under a rule), or `{n, v, c: '', p: 1}`, a plain fact such as a date range or a note (no key, no rule, and it may wrap). A layer of targets is the SVG overlay `.chart-hits` or any element with `data-hits` (the unit matrix): charts.js gives each layer one tab stop and skips targets a container query hides.

**Formatting helpers** are public and tested: `Chart::number()` (1,284, with a true minus sign), `Chart::compact()` (12.9K, 128K, 4.2M), `Chart::bytes()` (512 B, 1.5 KB, 2.1 GB), `Chart::ticks()` and `Chart::textWidth()`. The tests are in `tests/Unit/ChartTest.php`.

## 8. Workspace patterns

Every role dashboard is composed from the primitives below (`public/assets/css/app.css` §25; live examples at `/_design?only=workspace`). The rules of composition:
- **One focal block** per dashboard: a `.focus-panel` (or, for a single key record, a `.record-hero`) says what matters now, in words, with its one primary action.
- Then a `.kpi-row` of the few figures worth a glance (never a grid of identical zeros: a queue that is clear becomes `.is-zero`, the one that needs action `.is-attention`).
- Then sections, each under a `.section-head`: queues (`.queue-list`), recent activity (`.activity-feed`), a chart panel, meters (`.meter-list`).
- Workspace eyebrows are plain: the logo and the top bar already carry the stripe (§2).
- **One panel title size.** Every block in a dashboard row titles itself at **18px bold**: a `.section-head h2`, a `.card h2` or `.card-title`, and a chart's `.chart-title`. A chart's sentence headline ("Checks are up 21% on the previous 30 days") *is* that title, its subtitle the line below. `.section-head-lg` (24px) is for page-level sections outside panels.
- Layout queries use the **`block` container**: `.content-inner`, `.public-main`, `.ds-main` and every `.dash` cell are `container: block / inline-size`, so a primitive adapts to the width it is actually given (a `.kpi-row` in a `span-6` cell behaves like a narrow row).

### `.dash` — the dashboard body

A 12-column grid (gap `--s-5`). A row uses **one of three splits: 8 + 4, 6 + 6 or 4 + 4 + 4** (`.span-12`, `.span-8`, `.span-6`, `.span-4`; `.span-7` and `.span-5` are kept as aliases of 8 and 4, so an old 7 + 5 lands on 8 + 4; `.span-3` is for tiles only). A child without a span is full width. At ≤ 1119px it becomes 6 columns (`span-12/8/7/6/5` → full width, `span-4/3` → half, except the partner of an 8 + 4 pair, which takes the row); at ≤ 767px one column. Children's own margins never add to the gap.

Blocks sit at the **top** of their row (`align-items: start`): a short chart never stretches into an empty card. Only a column or line chart panel that is its cell's only child fills the row, because it settles on its baseline and turns the spare height into headroom above the plot (neighbouring x-axes line up). So **pair short charts with short charts** (4 + 4 + 4), and give a chart its partner's height only where the pair is predictable (the landlord's trend line grows 72px per queue row beside it).

A block made of a `.section-head` over a `.queue-list` or an `.activity-feed` **becomes that panel itself**: 12px radius, hairline, `--card-pad`, the heading inside (never a heading above one box beside a box with its heading inside). Cards and chart panels in a dashboard share the 12px panel radius.

```html
<div class="dash">
  <section class="focus-panel span-12">…</section>
  <div class="kpi-row span-12">…</div>
  <section class="span-8"><div class="section-head">…</div><ul class="queue-list">…</ul></section>
  <section class="span-4"><div class="section-head">…</div><ol class="activity-feed">…</ol></section>
  <section class="span-8"><?= Chart::line(…, ['panel' => true, 'heading' => 'h2']) ?></section>
  <section class="card span-4"><div class="section-head">…</div><div class="meter-list">…</div></section>
</div>
```

### `.focus-panel` — the one focal block

A 12px-radius paper card with 40px padding: copy on the left (`.focus-copy`: an `.eyebrow`, a `.focus-title` headline or a `.focus-figure` hero number, a `.focus-lead` sentence, `.actions`, optional `.kv-inline`), media on the right (`.focus-media`: an illustration or a chart). Variants: `.focus-panel-ink` (black surface, white type, the illustration inverts, primary button turns white, focus ring turns gold) and `.focus-panel-canvas` (canvas plane; charts inside use the canvas as their surface). On phones it stacks with the media last, or first with `.focus-media-first` (on the panel or on the media), and a spot or small drawing is **cropped to its subject** (at most 280px wide, the empty viewBox margins above the objects and below the ground cut), so there is no band of air around a small drawing. Without a `.focus-media` it is one column.

```html
<section class="focus-panel" aria-labelledby="focus-title">
  <div class="focus-copy">
    <p class="eyebrow">Needs you today</p>
    <h2 class="focus-title" id="focus-title">3 tenants are waiting for an identity check.</h2>
    <p class="focus-lead">A tenant cannot confirm a tenancy until their identity has been checked.</p>
    <div class="actions"><a class="btn btn-primary" href="/admin/identity">Review identity checks <?= icon('arrow-right') ?></a></div>
  </div>
  <div class="focus-media"><?= illustration('identity-check') ?></div>
</section>
```

**Status pills.** Views never keep their own status → colour maps: `status_badge($domain, $status, ?$text, $class = '')` (`app/Core/helpers.php`) prints the pill, with the tone from `status_tone()`. Domains: tenancy, certificate, request, user, institution, endorsement, trust, outcome, zrp, review, notice, flag, audit, comment, dispute, conflict, consent, unit, household, member, household_por, member_por. Pass `'badge-lg'` as `$class` for the pill in a `.record-hero` head.

### `.section-head` — the heading above every block

An `h2` at the one panel title size (18px bold; `.section-head-lg` for 24px page-level sections), an optional `.muted` subtitle, and right-aligned actions: a `.section-link` (with an `arrow-right` icon that slides on hover) or an `.actions` group (a right-aligned group: write its `.btn-primary` last).

```html
<div class="section-head">
  <div><h2 id="queues">Work waiting for you</h2><p class="muted">Oldest first.</p></div>
  <a class="section-link" href="/admin/queues">Open all queues <?= icon('arrow-right') ?></a>
</div>
```

### `.kpi-row` — stat tiles that fill every row

A count-aware grid of `.stat` tiles (hand-written or `Chart::statTile()`), all with **one anatomy** (§7: label row, figure, one sub-line; a sparkline on every tile or on none; no icon chips): rows of three with the last row completed by pairs; rows of four when the block is ≥ 800px (2, 3, 6 and 9 tiles take halves or thirds; 5, 7, 10 and 11 complete the last row with larger tiles); five in a row from 1040px; pairs on phones, an odd count leading with a full-width first tile. There is never a half-empty row. Tiles share their label, figure and meta rows (CSS subgrid), so figures line up even when one label wraps or one tile has no delta. A legacy `.grid` of `.stat` tiles gets the same behaviour.

```html
<div class="kpi-row">
  <?= Chart::statTile('Verifications today', 528, ['delta' => 6.5, 'deltaGood' => true, 'spark' => $last12]) ?>
  <?= Chart::statTile('Identity checks waiting', 3, ['attention' => true, 'href' => url('/admin/identity')]) ?>
  <?= Chart::statTile('Disputed tenancies', 0, ['hint' => 'Nothing to review']) ?>
</div>
```

### `.queue-list` — work waiting

A bordered list; each `li` is one whole-row link: a 40px `.queue-icon` bubble, `.queue-text` (a `strong` label and a `.queue-hint`), a right-aligned `.queue-count` (tabular) and an arrow. `li.is-attention` (count > 0 that needs action): an ink count pill and a gold icon bubble. `li.is-zero`: muted text, no pill, a green check and the word the view writes, **"Clear"**. It replaces grids of identical zero tiles. (`.queue-row` in place of the `<a>` makes a row that is not a link.)

```html
<ul class="queue-list">
  <li class="is-attention"><a href="/admin/identity">
    <span class="queue-icon"><?= icon('id-card') ?></span>
    <span class="queue-text"><strong>Identity checks</strong><span class="queue-hint">Tenants waiting for an identity check</span></span>
    <span class="queue-count">3</span></a></li>
  <li class="is-zero"><a href="/admin/ratings">
    <span class="queue-icon"><?= icon('star') ?></span>
    <span class="queue-text"><strong>Rating disputes</strong><span class="queue-hint">Disputed comments to moderate</span></span>
    <span class="queue-count">Clear</span></a></li>
</ul>
```

### `.activity-feed` — recent events

A vertical list with hairline separators: a 32px `.feed-icon` bubble (neutral by default; `.is-good` green, `.is-warning` gold, `.is-bad` red, only for an outcome), `.feed-text` with a `strong` subject, and a muted `.feed-time` on the right. Never plaintext personal data beyond what the viewer may already see.

```html
<ol class="activity-feed">
  <li><span class="feed-icon is-good"><?= icon('check') ?></span>
      <p class="feed-text"><strong>Tendai Moyo</strong> confirmed tenancy <span class="ref">TN-7K2P-Q9XD</span></p>
      <time class="feed-time" datetime="2026-09-25T09:02">12 min ago</time></li>
</ol>
```

### `.meter-list` — a stack of meters

`Chart::meter()` outputs with consistent spacing and a hairline between them. Plain meters are ink; status meters carry their glyph and label.

```html
<div class="meter-list"><?= Chart::meter('Occupancy across managed units', 412, 474, ['unit' => 'units']) ?>
  <?= Chart::meter('Identity checks inside 48 hours', 181, 188, ['status' => 'good', 'statusLabel' => 'On target']) ?></div>
```

### `.record-hero` — one key record as a document

A large 12px-radius card for a single record (a tenant's certificate): `.record-main` with an optional `.eyebrow-plain` kicker, `.record-head` (the reference in `.record-ref`, large tabular Manrope, and a status `.badge`), `.record-facts` (a `dl` of `div > dt + dd` in a 3-column grid; 2 in blocks ≤ 760px) and `.actions`. State modifiers `.is-valid`, `.is-expired` and `.is-revoked` change only the thin 4px left edge (green, deep gold, red); the badge says the state in words.

- **`.record-media`** (optional) holds a drawing up to 320px wide that **stands on the panel's lower edge** (its ground meets the edge), anchored to the record rather than centred in its column. Leave it out of data-dense records. In blocks ≤ 540px it is **dropped**, so the record comes first; `.record-media-keep` keeps it (small, after the record).
- **Facts.** Values wrap: references, codes and badges inside `dd` wrap rather than run past the card. `.record-fact-wide` on a fact's `div` takes the whole row (an address, a long property name); `.record-fact-prose` takes the whole row and reads as body text (regular weight, body colour, 72ch): a reason, a note, an outcome sentence.
- **`.record-hero-compact`** is the same document in a list or beside other records: a smaller reference (20–24px), tighter padding and a drawing of at most 184px. An `a.record-ref` (the reference that opens the record) keeps the heavy type, underlined only on hover.

```html
<section class="record-hero is-valid" aria-labelledby="cert-ref">
  <div class="record-main">
    <p class="eyebrow eyebrow-plain">Proof of residence certificate</p>
    <div class="record-head"><p class="record-ref" id="cert-ref">POR-2026-DEMO01</p><span class="badge badge-success badge-lg">Valid</span></div>
    <dl class="record-facts"><div><dt>Holder</dt><dd>Tendai Moyo</dd></div><div><dt>Valid until</dt><dd>25 Mar 2027</dd></div></dl>
    <div class="actions"><a class="btn btn-primary" href="…"><?= icon('download') ?>Download PDF</a></div>
  </div>
  <div class="record-media"><?= illustration('certificate-valid') ?></div>
</section>

<article class="record-hero record-hero-compact is-expired">
  <div class="record-main">
    <div class="record-head"><a class="record-ref" href="…">POR-2025-8QHM2A</a><span class="badge badge-warning">Expired</span></div>
    <dl class="record-facts"><div><dt>Expired</dt><dd>1 Aug 2026</dd></div>
      <div class="record-fact-prose"><dt>Reason</dt><dd>The tenancy ended on 31 August…</dd></div></dl>
  </div>
  <div class="record-media"><?= illustration('certificate-expired') ?></div>
</article>
```

### Certificate stage — a certificate and the phone that checked it

`app/Views/partials/certificate-stage.php` (styled in `app.css` §26) is the one composition for the landing's product moment and a tenant's own certificate: the certificate drawn like the real PDF (the green frame, the house mark, the reference, the holder and address, the two dates, the QR block and its note) and, beside it, a phone that has just scanned the code and answers at display size. The phone answers the way the public check page does: **Valid** (green, a check), **Expired** (gold, a clock, ink word) or **Revoked** (red, a cross). The paper never changes with the status: a printed copy looks intact whatever it says, which is the point the phone makes.

```php
<?php
$stage = [
    'reference' => $certificate['reference'],
    'holder' => $holderName,               // real mode; omit (or 'redacted' => true) for the landing's bars
    'address' => $address,                 // one line; null prints "Address withheld at holder's request"
    'city' => $city,                       // after the address, or alone under the withheld note
    'issued' => $certificate['issued_at'],
    'validUntil' => $certificate['expires_at'],
    'status' => $certificate['live_status'],    // valid | expired | revoked
    'statusDate' => $revokedOn,           // revoked: the day it was revoked (the phone's second row)
    'qr' => $qr,                           // TenantCertificatePageService::qr() geometry, or null (no code while not valid)
    'panel' => true,                       // stand it on an ink panel (.cert-stage-ink)
];
require __DIR__ . '/../partials/certificate-stage.php';
?>
```

- **Modes.** Redacted (`'redacted' => true`, the default when no holder is given): blank bars stand in for the name and address, and the landing's sample code is drawn. Real: the holder's own name and address, escaped with `e()`; the QR is drawn only from module geometry whose path matches the run alphabet `TenantCertificatePageService::qr()` emits (anything else is refused and the muted placeholder is drawn). `phoneText` replaces the line under the word; `label` the scene's accessible description (by default the reference, the dates and the status, never the holder's name or address); `id` names the figure.
- **Layout.** `'layout' => 'fluid'` (the default) wraps the scene in `.cert-stage.cert-stage-fluid`, a container (`cert-stage`) that lays it out by its own width with the landing's breakpoints said as container widths (1071, 912 and 568px of content): side by side with the phone overlapping the certificate's margin, then the phone in a narrower column, then (phones) the certificate full width with the phone below it, pulled up over its lower right. It keeps room for the phone that stands below the certificate's edge. `'landing'` outputs the bare figure; public.css keeps that band's viewport breakpoints, so the landing is pixel-identical to the drawing it was built as.
- **Surface.** The certificate is paper with an inset green frame, so it needs a dark or canvas ground: `'panel' => true` stands it on an ink panel (20px radius; 12px and tighter padding in blocks ≤ 760px). The scene is one `role="img"`: nothing inside it is focusable, so put the actions (Download PDF, share) outside it.

### `.toolbar` — chips and a search above a list

Filter chips (`.chip-group`) on the left and a search or select form (`.toolbar-search`) on the right. The search drops under the chips when they need the room and takes the full width on phones (at 16px, so iOS never zooms). The chips wrap onto as many rows as they need, so no option is ever hidden behind a scroller. The current chip says `aria-current="true"` (the page's one `aria-current="page"` is its breadcrumb).

```html
<div class="toolbar">
  <nav class="chip-group" aria-label="Filter by status">
    <a class="chip" href="?status=" aria-current="true">All <span class="count">24</span></a>
    <a class="chip" href="?status=disputed">Disputed <span class="count">3</span></a>
  </nav>
  <form class="toolbar-search" method="get" role="search">
    <label class="sr-only" for="q">Search tenancies</label>
    <input type="search" id="q" name="q" placeholder="Reference, tenant or stand">
    <button class="btn" type="submit"><?= icon('search') ?>Search</button>
  </form>
</div>
```

### `.details-flush` — a disclosure with no box

The generic `<details>` is a bordered box. Inside a card, a record or a table row use `details.details-flush`: no border, background or margin, the summary a plain 44px text row with the chevron after its words, the content flush under it. It has the generic rule's specificity and comes later, so it always wins without a `details.` prefix of your own.

```html
<details class="details-flush"><summary>Show the 6 applied migrations</summary><ul class="list-plain">…</ul></details>
```

### `.file-drop` — the one file picker

A `<label class="file-drop">` holding an upload icon (`.file-drop-icon`), a title (`.file-drop-title`), the accepted types and size (`.file-drop-hint`), the chosen file's name (`.file-drop-name`, filled by `app.js`) and the native `<input type="file">`. With JavaScript the input covers the zone invisibly, so a click, a tap or a dropped file all land on it natively (a drag over the zone shows `.is-dragover`; a chosen file `.has-file`); without JavaScript the native control shows inside the zone. The zone takes the focus ring when the input is focused, and the red edge when its `.field` has an error.

```html
<div class="field">
  <label class="file-drop" for="document">
    <span class="file-drop-icon"><?= icon('upload') ?></span>
    <span class="file-drop-title"><u>Choose a file</u> or drop it here</span>
    <span class="file-drop-hint">PDF, JPG or PNG, up to 5 MB</span>
    <span class="file-drop-name" hidden></span>
    <input type="file" id="document" name="document" accept=".pdf,.jpg,.jpeg,.png">
  </label>
</div>
```

### `.timeline-rail` — milestones

Horizontal milestones on a hairline (vertical in blocks ≤ 400px): `li.is-done` (ink dot; the line after it is ink), `li.is-current` (a gold ring with an ink edge; add `aria-current="step"`) and plain `li` for upcoming (a hollow dot). Each has a `.rail-label` and a `.rail-date`.

```html
<ol class="timeline-rail">
  <li class="is-done"><span class="rail-label">Invited</span><span class="rail-date">1 Mar 2026</span></li>
  <li class="is-current" aria-current="step"><span class="rail-label">Certificate issued</span><span class="rail-date">25 Sep 2026</span></li>
  <li><span class="rail-label">Renewal due</span><span class="rail-date">25 Mar 2027</span></li>
</ol>
```

### History timeline — a person's or a property's history

`app/Views/partials/history-timeline.php` (styles: `workspace.css` §G `ws-lk-*`) renders the events a lookup service built with `App\Services\Lookups\Timeline`, newest first, as a vertical rail: the period on the left (from, to, how long), an icon node on a hairline (gold-filled while current, dashed while upcoming, grey when past) and the event as a hairline card (its kind, a headline, a status pill from `status_badge()`, up to a few facts and, for a household, its people with their own periods). In blocks ≤ 620px the period moves above the event. Use it wherever a history has more than a handful of milestones (the lookups, the ZRP case); `.timeline-rail` stays for short horizontal milestone rows. The partial renders only the keys it is given, so what a role may see is decided by its service.

### Household panel — the tenant's household on any page about them

`app/Views/partials/household-panel.php` (styles: `workspace.css` §H `ws-hp-*`) renders what `App\Services\HouseholdPanelService` built for the viewer: a card whose left edge marks the state (green registered here, gold pending, ink elsewhere, grey none), an eyebrow with the household reference, the state as the heading, a hairline strip of facts, the members as §E member rows (initials, relationship, age, masked number, dates) and former members in a `.details-flush` fold, or, at composition level, the size as a large figure beside relationship and age-band chips. It always renders, even with no household. Set `$panel`, `$panelId`, `$panelClass`; `$panelEmbedded = true` drops the card for use inside another card (the ZRP subject); `$panelAction` (a closure returning HTML) adds a control per current member (the administrator's delisting).

### `.empty-state-compact` — empty inside a card

A 160px drawing, one line and at most one action, with no plane of its own (the card is the box: never a box inside a box). Inside a card, the plain `.empty` and `.empty-state` also drop their canvas plane.

```html
<div class="empty-state empty-state-compact">
  <div class="empty-art"><?= illustration('empty-inbox') ?></div>
  <p>No invitations to confirm. When a landlord records a tenancy for you, it appears here.</p>
  <div class="actions"><a class="btn btn-small" href="…">Complete your profile</a></div>
</div>
```

### Tables, forms and filters

- **Record tables stack whenever their columns do not fit.** `app.js` copies each column heading into `td[data-label]` and adds `.table-stack` on phones (≤ 600px) **and at any width where the table would overflow its wrap** (a tablet, a narrow dashboard cell), so a Status or Action column is never hidden off the edge of a card. Every row becomes a card whose first cell is its title and whose other cells read "heading, value"; the title link is **stretched over the whole row** (the row is the target, not a 21px line of text), while buttons, forms and other links in the row stay above it and keep their own targets. Long identifiers (references, codes, e-mail addresses) and long badges wrap inside the value column.
- **Key/count and numeric tables keep their columns**: a two-column table ("Status | Count"), a table whose headings after the first are all `.text-right`, or one whose body cells after the first are all figures (12, 1,284, 38%, —) is detected automatically; mark any other matrix `.table-scroll` (or `.table-keep`). While such a table (or a chart's "View as table") overflows, its wrap gets `[data-overflow]` (a visible scrollbar and a hairline edge) and a "Scroll sideways for more columns" hint. Without JavaScript every table keeps horizontal scrolling. `.table-wrap` is the containing block of everything inside it, so nothing positioned in a table (a visually hidden "Action" heading) can widen the page.
- **Tables on desktop.** Long machine strings (audit context, JSON, digests) break anywhere and are held to 44ch; a code alone in a cell stays whole; while the table keeps its columns, a cell that is only a link or a `.ref` stays on one line.
- **Definition lists (`.dl`).** The label column takes at most 38% (never less than 7rem), so a value never shrinks to a sliver; the element holding a `.dl` is an inline-size container, and when it is narrower than 420px each label sits above its value. References and badges in a value wrap.
- **Forms.** The 760px readability cap sits on the form, so every field, row and fieldset ends on the same edge. Filter layouts, forms holding a table or a row of four fields, and `.form-wide` opt out. A `legend` sits inside its fieldset as a title, so a long one wraps cleanly. **Never a box inside a box on a phone**: at ≤ 600px a fieldset inside a card is a titled group under a hairline (no border, no side padding) and its radio options are plain rows, so fields keep the card's width.
- **Character counters** (`data-counter`, `data-min-length`) stay muted until the field has been typed in or a submit was tried (never red on an untouched form). The field is described by its counter (`aria-describedby`); the counter itself is not a live region, and a hidden live region speaks only when the count crosses the minimum.
- **Filters.** `.filters-grid` (on a `.filters` toolbar or directly in a card) is a 4-column grid: fields take one column, `.span-2` two, `.span-4` and `.filters-actions` the whole row; 2 columns on tablets, 1 on phones. Secondary buttons on the canvas toolbar are outlined paper. On phones filter fields are 16px, so iOS never zooms into a focused field.
- **Action order.** Focus order is markup order and CSS never reorders controls, so where the `.btn-primary` goes follows the group's alignment:
  - **Right-aligned groups** end at the right edge, where the eye ends: `.page-header .actions`, `.section-head .actions`, `.toolbar-search`, a dialog's buttons. Write the `.btn-primary` **last** (the right-most). CSS keeps these groups on the right even when the header wraps (`margin-left: auto`), so the rule holds at every width; on phones they take the full width and the primary is last in reading order.
  - **Left-aligned rows** start at the left edge, where reading starts: landing and hero CTAs (`.home-cta`), `.focus-copy .actions`, `.record-main > .actions`, form `.actions`, `.filters-actions`, empty states (every other `.actions`). Write the `.btn-primary` **first** (the left-most), then the secondary actions.

## 9. Public pages

The landing page and the guest and own-account screens are styled in `public/assets/css/public.css`, loaded after `charts.css`. Every rule there is scoped to one of two class families, so it never restyles a workspace page:
- `home-*` belongs to the landing page (`app/Views/home/index.php`, in `layouts/public`);
- `pub-*` belongs to the sign-in, two-step sign-in, registration, recovery, certificate check and `/account/*` screens.

The class inventory is in the header of `public.css`.

**Landing contract (`/`).** `HomeController::index` sends signed-in users to `/dashboard`. Guests get one story in full-width bands, alternating paper and `.section-canvas`:

1. Hero. Its home stands on the brand stripe (`.il-flag`), the page's one sanctioned stripe beyond the logo and the top bar, so every eyebrow on the landing is plain.
2. 01 Problem.
3. 02 Solution.
4. 03 How it works.
5. 04 Result: the one full-bleed `.section-ink` product moment (`home/_stage.php`): the shared certificate stage (`partials/certificate-stage.php`, §8, redacted, `'layout' => 'landing'`), a certificate drawn like the real PDF with a phone showing "Valid" beside it (side by side from 601px, stacked below), then the four answers and the inline check, a GET to `/verify` with the field `code`.
6. 05 Who it is for.
7. 06 Privacy by design.
8. One closing `.section-ink` band.

Each band opens with a `.home-kicker` (an ink numeral pill and a label) and a `.home-h2`. Split bands put `.home-copy` first in the DOM and the `figure.home-art` after it; below the desktop split the art follows the heading and lead, centred and capped. The bands vary their layout (split, centred, an asymmetric 8/4 statement), and landing drawings stand on no grid tile. Quoted limits (certificate validity, the ZRP grant cap) come from the live settings. The page carries no statistics, testimonials or personal data. `[data-reveal]` blocks fade up once, on screen only, and never under reduced motion or without JavaScript.

**Public form screens.**
- They reuse the split shell (`.auth-split` > `.auth-split-form` + `.auth-split-panel`). The side panel is the partial `app/Views/auth/_panel.php`, driven by a `$panel` array: label, title, art, and optional steps, facts and note.
- Short tasks and answers use one centred `.pub-moment` card with the drawing on top: check your email, links that no longer work, the recovery pages and the second sign-in step.
- The certificate result (`/verify/{token}`, `verify/result.php`) renders in `layouts/public` as a full-width answer stage, `.pub-result-{valid|expired|revoked|not-found}` > `.pub-answer`: a 96px status glyph, the status word as `h1.pub-answer-word` at display size on the status tint, the reference (`.pub-answer-ref`), and three date tiles (`.pub-answer-dates`) with the date that decides the answer outlined in the status colour. It is at least a viewport tall, so the answer centres. Valid is green with a check, expired gold with a clock, revoked red with a cross, not found neutral with a question mark and the check form again. The privacy note and "Check another certificate" follow on paper (`.pub-result-foot`). The sign-in panel uses `result-verified`, so the landing hero drawing appears only on `/`.

**Cropped spot art.** Spot drawings (320×240) are sometimes shown at about 1.3–2× (`.home-art`, `.home-step-art`, `.home-guard-art`, `.pub-result-art`). There the viewBox margin is cropped: the svg is 130% wide with negative margins, so the drawing's own ground tile is the frame. Those containers also lower `--il-sw` and the text-bar stroke widths per breakpoint, so lines still read as 2px. The values are tuned by eye; a shared size-aware helper in `illustrations.css` would replace them.

# zenX Elite Shipper — instructions

**Version:** v1.1.4. **Requires:** Zen Cart 2.2.0–2.2.2 and PHP 8.0 or newer.
**Support thread:** https://www.zen-cart.com/threads/207576


> **Declared value, not zenX insurance:** Elite has no zenX Shipping Insurance module and adds no insurance premium or order-total charge of its own. A declared value (module setting blank = none, a number = per package, `subtotal` = package share of the shipment subtotal; per-region carrier field blank = inherit the module setting) is passed to the carrier (ShipStation `insured_value`, or direct UPS/FedEx/USPS declared value). If the carrier charges a declared-value fee, that fee is part of the carrier rate returned and is included in the shipping rate shown — it is not a separate zenX charge.

zenX Elite Shipper is a complete method/region shipping engine for Zen Cart,
with a classic method-and-region configuration model. You define as
many shipping **methods** as you need; each method covers a set of products,
has ordered **regions** for destinations, and each region prices its share
of the cart from a **rate table**. When different items in one cart ship
different ways, checkout offers **combinations** of methods that together
cover the whole cart, naming every shipment and where it ships from.

Live carrier rates come from the built-in direct **UPS, USPS and FedEx
calculators**, invoked by putting `ups`, `usps` or `fedex` in a rate table
and configured per region with your own carrier credentials. A minimal
`freight` flag follows the Rate Source switch: direct invokes the bundled Freightquote (Navisphere) LTL calculator, shipstation invokes the freight provider connected in ShipStation (below). This
package quotes shipping only: it does not purchase labels, provide tracking,
or book freight. There is no aggregator account, vendor-origin routing,
pickup-address list, free-shipping rule, zenX insurance module, or demo mode —
methods, regions and rate tables express the shipping offer (free shipping
is a zero rate; markup/handling/extra charges are region surcharge
tables).

## Box Manager

- **Box Manager** — define your warehouse boxes on its own tab in
  **Modules > zenX Elite Shipper > Box Manager tab**, with
  **Boxes / Add a Box / Padding / Flex Allowance** sub-tabs at the
  top, each section on its own page (name, length/width/height,
  max weight, active). Loose items pack into the smallest active box that
  the actual contents units pack into (any rotation, stacked items
  pack-tested — eight units never rate in a one-unit box) and whose
  max weight covers the contents; the chosen box dimensions are
  what carriers rate. Products flagged
  ships-in-own-box always ship alone in their own dimensions. Turn it off
  with **Use Box Manager** in the module settings; off / no box
  fits = a stacked bounding box for multi-unit contents. Existing zenX Shipping boxes are copied
  into Elite's own `zenx_elite_shipping_boxes` table once, when it is empty.

- **Box to Ship on the admin order screen** — with Box Manager
  on, the admin order page shows a **Box to Ship** row directly
  under **Vendors — Order From** (above Payment Method on
  stores without that row), naming the warehouse box(es) the
  chosen rate was rated on, with dimensions and weight, for
  every carrier. The packages are recorded at checkout in
  `zenx_elite_shipping_order_packages`; older orders are
  recalculated from the order's products and your active
  boxes. Contents with no dimensions entered cannot be
  box-picked: the row names the product and its weight
  instead of guessing a box, and the rate title shows the
  package weight (e.g. `Package: 50 lb`) until
  length/width/height are entered on the product. The row is
  injected by the module itself — no core edits — so it
  appears only while Elite Shipper is installed and enabled
  with **Use Box Manager** on.

- **USPS Priority Mail packaging choice** — **USPS Priority Mail
  Packaging** in the module settings chooses how Priority is
  packaged: `your_package` (default) = Priority in your own
  package only (`USPS Priority Mail (Your Package)`, quoted by
  weight/dimensions showing package size and pounds, no flat-rate
  sorting); `flat_rate_fit` = sort the flat-rate envelopes/boxes
  and, when the contents fit, show that flat-rate rate naming the chosen container —
  your package activates only when nothing fits; `cheapest` =
  quote both ways internally and show only the cheaper Priority
  rate (your package wins ties); `both` = show both Priority
  rates and let the customer choose. With Ground Advantage the
  first three choices show two USPS rows; `both` shows three.
  For the flat-rate choices, Priority sorts through every USPS
  Priority flat-rate envelope and box,
  smallest inside volume first: Small Flat Rate Envelope, Small
  Flat Rate Box, Legal Flat Rate Envelope, Flat Rate Envelope,
  Padded Flat Rate Envelope, Medium Flat Rate Box (top-loading),
  Medium Flat Rate Box (side-loading), Large Flat Rate Box. The
  contents themselves are pack-tested (any rotation, stacked items
  included), not the warehouse carton Box Manager chose. When they
  fit, the flat-rate Priority price is used as the
  packaging choice above directs,
  priced as that container — ShipStation
  `package_code` or the direct USPS container — but the customer
  title names the chosen container, e.g.
  `USPS Priority Mail - Medium Flat Rate Box (top-loading)` or
  `USPS Priority Mail - Flat Rate Envelope`, with no package
  size or weight. The smallest single container that holds
  everything always wins — contents are never split when a
  next-size-up envelope/box fits them all, and contents are
  recombined across warehouse cartons before fit-testing.
  Only when no single container fits do contents split,
  across the fewest containers, then the cheapest flat-rate
  total, then the smallest total volume; mixed containers
  are allowed (e.g. a Medium box plus a Padded envelope),
  and the container prices are summed. When a single unit fits
  nothing, only your-own-package Priority shows; no weight band
  (such as 5 lb) is needed as a size proxy. Products with no
  dimensions entered cannot be fit-tested and get
  your-own-package Priority only. Own-box and over-70-lb
  packages never fit flat-rate. Flex allowances are edited in **Modules > zenX Elite Shipper > Box Manager tab > Padding / Flex Allowance** (not in the module settings), where you enter your own measurements: **Envelope flex allowance (in)** (default 0.5) and **Box flex allowance (in)** (default 0.25) add extra thickness only when fit-testing flat-rate envelopes/boxes, because envelopes bulge and box lids flex; footprints and rated container sizes stay true. Set either to 0 for strict inside dimensions. The container must still close within its normal folds. Flat-rate Priority shows the
  container name only (no size/weight); your-own-package
  Priority always shows its box size and
  pounds, like the other carriers.

- **Package size + processing days in rate titles** — each quoted
  rate except flat-rate USPS Priority shows the package size it was rated on (e.g. `Package:
  20x6x6 in, 4.4 lb`) and warehouse processing, e.g.
  `Processing: 2 days | Ready by Dec 22` on pickup/flat rates, or `Processing: 2 days | ETA: arrive by Dec 24` on carrier rates with a transit estimate (never both Ready by and ETA; business days, weekends
  skipped). Processing Days is set once per method and applies to
  pickup, flat and carrier rates alike; **0 hides processing
  display**. Untick **Show Package Size** / **Show Processing
  Days** on a method, or set the module settings of the same name
  to False, to disable either part. Title tags `{package_size}`,
  `{processing_days}`, `{ready_date}` and `{processing_info}`
  place the parts manually instead of auto-appending. For a
  free-shipping method that should show only its qualified
  message, set its Method Title to e.g. `FREE Shipping - Your
  order qualified for free shipping` and untick both Show boxes
  on that method.

- **Residential/commercial auto detection** — **Residential/Commercial
  Auto Detection** in the module settings decides how parcel rating
  (UPS/FedEx/USPS, direct and ShipStation alike) and the freight
  delivery-location default tell a home from a business. `company`
  (default, legacy behaviour) = company name filled in rates commercial,
  blank rates residential. `company_address` (recommended) = commercial
  only when a company name is entered **and** the street address itself
  classifies commercial through ShipStation/Google/UPS/FedEx/USPS address
  validation (whichever credentials are entered, Rate Source order
  first; results cached 90 days by hashed address — no raw address is
  stored), so typing a made-up company name at a house still rates
  residential, and an unknown classification rates residential too.
  `address` = address classification alone, company name ignored.
  `off` = always residential. Estimator quotes with no street address
  rate residential and make no classification call; checkout uses the
  entered delivery address. A per-carrier **Residential** setting forced
  to yes/no still overrides the auto decision — leave it on `inherit`
  for auto detection. Freight: the customer delivery-location picker
  still wins, then a region delivery location; otherwise an informed
  auto decision defaults freight to Residence or Commercial - No Dock
  (a commercial address does not prove a dock), shown short on the
  freight rate. USPS prices do not split residential/commercial, but
  the same decision is sent for consistency.

- **Clean freight titles + customer freight delivery picker** —
  freight carrier rows read clean like zenX Shipping, e.g.
  `Freight — Tforce Freight Standard | 1 Pallet 48x40x36 |
  ETA: arrive by Dec 24 (incl. 2-day processing)`: no vendor/method
  prefix, no weight or carton clutter, pallet summary instead of
  packages, and one ETA arrive-by date (processing + carrier transit
  business days, weekends skipped; a transit range uses its far
  end). No transit estimate = ready date only, never a guessed
  arrival. Turn it off with **Clean Freight Titles** in the module
  settings to use the method title template instead; parcel rates
  keep `ETA: arrive by Dec 24` (**Show ETA (Arrive By) in Rate
  Title**). Identical parcel packages are grouped in the title,
  e.g. `Packages: 24 x 48x7x5 in, 26.15 lb each (627.6 lb total)`.
  When a freight rate is quoted, shoppers also get a
  **SELECT YOUR DELIVERY LOCATION TYPE** picker in the shipping
  estimator and at checkout. It is hidden on parcel-only, pickup,
  local-delivery and free-shipping quotes. Choices are
  Residential / Home,
  Commercial Business, Commercial with Dock, Construction Site,
  Terminal Pickup — and their choice overrides the freight
  delivery-location defaults when freight (LTL) is rated, on both
  Rate Sources (direct Freightquote and ShipStation freight).
  Non-terminal choices show short on the freight rate (e.g.
  `Residential curbside liftgate`); Terminal Pickup shows in the
  dropdown only. The picker sits under the **Available Shipping
  Methods** title, above the rates. On Terminal Pickup, the
  carrier terminal street address + phone show only in a box
  right under the picker (cheapest freight carrier), never in a
  carrier row, with a **Get Directions** button opening Google
  Maps directions to the terminal, looked up near the customer
  ZIP through Google Places — set **Google Places API Key** in the module settings
  (blank = no lookup, no address) and turn it off with **Show
  Terminal Pickup Address + Phone**. Turn the picker off with
  **Customer Freight Delivery Picker** in the module settings.

## Install

1. Back up your store files and database.
2. Copy the `ZenxEliteShipper` folder into `zc_plugins/` so the package is at
   `zc_plugins/ZenxEliteShipper/v1.1.4/`.
3. In admin, go to **Modules > Plugin Manager**, find **zenX Elite Shipper**
   and install it. The installer creates the `zenx_elite_shipping_*` tables (with
   your `DB_PREFIX`), registers **Modules > zenX Elite Shipper**, and adds
   the configured custom product field / individual-rate columns when
   missing.
4. Go to **Modules > Shipping**, install **zenX Elite Shipper** (module code
   `zenxeliteshipper`), and configure it. It ships disabled with blank
   credentials; leave it disabled until methods are configured. A carrier
   flag with no credentials entered simply yields no rate.
5. Configure methods and regions in **Modules > zenX Elite Shipper**, then run
   the staging test checklist below before enabling.

Two Zen Cart settings matter:

- **Configuration > Shipping/Packaging > Maximum package weight:** set this
  very high. Zen Cart can pre-split an order into multiple shipments before
  Elite Shipper quotes, which multiplies rates; Elite Shipper's own
  per-region maximum package weight should govern splitting.
- Elite Shipper ignores Zen Cart's tare/packaging-weight settings for its
  methods; the per-region packaging-weight table is the tare mechanism.
- For geolocation regions, your store shipping-address country and postcode
  (Configuration > Shipping/Packaging) must be valid, or you will get a
  configuration error instead of a distance match.

## Running alongside zenX Shipping

Elite Shipper is a **separate module** from zenX Shipping, with its own
identity throughout: plugin `ZenxEliteShipper`, shipping module code
`zenxeliteshipper`, `MODULE_SHIPPING_ZENXELITESHIPPER_*` settings,
`zenx_elite_shipping_*` tables and its own language defines. Install it
alongside zenX Shipping; installing, upgrading or uninstalling Elite never
modifies zenX Shipping tables, settings, triggers, registration or files.

When Elite has no methods yet and zenX Shipping tables exist, the installer
makes a one-time **conversion copy** (read-only on the source): methods,
regions, selections, carrier configs and postcode geolocation are copied
into the Elite tables, with shipping-tag links converted to custom-field
selections (custom field `Shipping`, value = former tag). No credential
values are copied — enter direct carrier credentials (or a ShipStation
API key, with Rate Source set to shipstation) in the Elite module
settings. Rate tables using `freight` need a freight calculator class
configured or they yield no rate. Methods that relied on features Elite
does not have (pickup offers, free-shipping rules, bulk-carton or freeze
rules, delivery dates) should be re-expressed as methods/regions/rate
tables — for example a `<numitems>0-3:contact,4-*:freight</numitems>`
band. Test-quote before enabling on a live store, and disable whichever
module you are not using so customers see one set of rates.

## Carrier calculators: UPS, USPS, FedEx and Freightquote

There are no separate carrier modules to install: the UPS, USPS and FedEx
calculators are built in. A carrier is invoked purely by putting its flag
(`ups`, `usps`, `fedex`) as the rate in a region's rate table; the region
then carries that carrier's calculator configuration — source country,
services
to be quoted for, and carrier options such as pickup/drop-off type and
account vs list rates. Each selected service the carrier returns becomes a
separate checkout option, with the service name as the method extra title.
Credentials themselves live once in the module settings (below), never in
per-region configuration. If a carrier lookup fails (no credentials, bad
credentials, timeout, no services, invalid address), that leg is simply
unavailable, debug output explains why, and other combinations are still
offered — checkout never fails with an error page. No quote is attempted
until a delivery postcode is specified.

The `freight` flag follows the **Rate Source** switch: direct invokes the bundled **Freightquote (Navisphere) LTL calculator**; shipstation invokes the **freight provider connected in ShipStation**. Enter Direct Freightquote Mode, Client ID, Client Secret and
Customer Code in Modules > Shipping > zenX Elite Shipper (sandbox first,
then production), plus the default delivery location, liftgate, fallback
freight class, pallet tare, price modifier/handling and Rate Type
(cheapest carrier only, or all carriers). Each region's Freight
calculator panel can override freight class, liftgate/origin liftgate,
delivery location (Residence, Commercial - No Dock, Commercial - With
Dock, Construction Site, Terminal Pickup), inside delivery, and the
carrier SCACs offered (Services To Be Quoted For). Product freight class,
pallet dimensions, NMFC, package type, hazmat and pallet quantity are read
from `zenx_freight_*` product columns when present, else the legacy
`products_freightquote_*` columns. Origin is the method Source
city/state/postcode (no street address). Quote only — no freight is
booked. Freight tables evaluate on total shipment weight, even when
cartons ship in their own boxes. Missing credentials or an API failure yields no rate and a debug
note. An optional **Freight Calculator Class** setting (or per-region
`calculator_class`) can override the bundled calculator with a PHP class
exposing `public static function quote(array $context): array`.

**Units Per Pallet:** freight pallet counts read the
`products_pallet_qty` product column. You do not need a separate
plugin for it: the Elite installer adds that column automatically
when it is missing, and Elite shows a **Units Per Pallet** field on
the admin product edit page. If you already use **zenX Product
Fields** or **Numinix Product Fields**, that plugin provides the
same field (same column, same label) and Elite leaves it to that
plugin — values you already entered are used as-is.

**ShipStation freight (Rate Source = shipstation):** freight flags quote
through the freight provider connected in ShipStation
(`POST /v2/freight/quotes`, quote only — no freight is booked), using the
ShipStation API key. The **ShipStation Freight** settings in
Modules > Shipping > zenX Elite Shipper set the optional provider account
ID (blank = auto-discover), default delivery location, liftgate,
notify-before-delivery, fallback freight class, pallet tare, price
modifier/handling and Rate Type. Region calculator overrides (freight
class, liftgate/origin liftgate, delivery location, inside delivery,
carrier SCACs) and product freight fields work the same as direct.
Switching Rate Source back to **direct** returns freight to Freightquote.
The Custom Product Field is configured once, in Method Management
(edit a method), not in the module settings.

### Direct UPS setup

1. Create an app in the UPS developer portal and note its **Client ID** and
   **Client Secret**; have your **UPS account (shipper) number** ready.
2. In the module settings enter Direct UPS Client ID, Client Secret and
   Account Number yourself. They are never migrated from older software.
3. Leave **Direct UPS Mode** on `sandbox`, pick **Direct UPS Services**
   from the dropdown (Ctrl/Cmd-click for several),
   **Pickup Type** (daily pickup usually prices lower than customer
   counter), **Residential Default**, **Negotiated Rates** (account rates;
   needs the account number) and **Declared Value** (declare each package's
   merchandise value; carrier fees may apply).
4. Test-quote in sandbox, then switch Mode to `production` and test again
   with a real address before enabling for customers.

### Direct FedEx setup

1. Create a project in the FedEx developer portal and note its **Client ID
   (API key)** and **Client Secret**; have your **FedEx account number**
   ready.
2. Enter Direct FedEx Client ID, Client Secret and Account Number yourself.
3. Leave **Direct FedEx Mode** on `sandbox`, pick **Direct FedEx Services**
   from the dropdown (Ctrl/Cmd-click for several), **Pickup Type**
   (drop-off at FedEx location, contact FedEx to schedule, or scheduled
   pickup), **Residential Default**, **Account Rates** and **Declared
   Value**. Per-region carrier configuration can add packaging type,
   Saturday delivery and signature options.
4. Test-quote in sandbox, then switch to `production` and re-test.

### Direct USPS setup

1. Create an app in the USPS developer portal (prices API) and note its
   **Client ID** and **Client Secret**.
2. Enter Direct USPS Client ID and Client Secret yourself. Account Number is optional and only needed for account pricing.
3. Leave **Direct USPS Mode** on `sandbox`, pick **Direct USPS Services**
   from the dropdown (Ctrl/Cmd-click for several), **Account Pricing**,
   **Destination Entry**, **Residential Default**, **Declared Value** and
   **Signature**. Per-region carrier configuration can add machinable and
   extra-service options.
4. Test-quote in sandbox, then switch to `production` and re-test.

Keep all credentials private, use sandbox modes until quotes look right, and
remember a missing destination postcode cannot be live-rated: the customer
is told a postcode is required rather than shown a silent failure.

## Methods

Manage methods in **Modules > zenX Elite Shipper**. The method list is ordered;
each method shows its number and admin title, with visible **Edit**,
**Move Up**, **Move Down**, **Clone**, **Disable/Enable** and **Delete**
controls beside it, an Enabled/Disabled badge, and a collapsible **Show Method Summary & Other Controls** expander with its main settings. The list toolbar (method order / grouped / Name A-Z view, custom-field value filter, per-page and search) stays pinned while you scroll, and pagination with Show All sits above and below the list. **Insert** adds a
new method; **Clone** copies a fully configured method (selection, regions,
rates and scheduling are duplicated, then edited independently — the fastest
way to make a same-service/different-products variant); **Delete** removes
the method with its regions, selections and calculator configurations after
a confirmation. JavaScript is required for the configuration
utility, including the selector popups. Admin profiles can grant each part
of the utility independently; a restricted admin without a grant gets a
clean access-denied, so grant the whole utility to anyone who configures
shipping.

Each method has:

- **Admin title** — admin-only disambiguator beside the method number; never
  shown to customers. Two methods can share a customer title and differ only
  here.
- **Customer title** — shown at checkout and recorded on the order, so make
  it self-explanatory (include the service name). HTML is allowed for
  emphasis, line breaks and a description line (see Titles).
- **Enabled** — disabled methods never quote.
- **Product selection** and **fallover** (next section).
- **Availability and shipping scheduling** and **usage limit** (Scheduling).
- One or more ordered **regions**, each with its own rate table and settings.

Rates are in your store's default currency and weights in your configured
weight unit; the displayed weight unit follows your store language
weight-unit string.

## Product selection and fallover

A method covers the cart items its selection picks out — its **applicable
products**. Applicable weight, price and item count drive its rate table.

- **Specific selection:** pick categories (multiple at once), manufacturers
  (multiple at once), individual products (for products with attributes,
  either bind the method to one exact attribute set or choose all options),
  and/or custom-field values. An item selected by two methods can ship by
  either; an item selected by none cannot use those methods.
- **Fallover:** a fallover method covers every product **not** assigned to
  any other method — the catch-all for the rest of the catalogue. If a
  fallover method also explicitly lists specific items, those items are
  covered by both their specific method(s) and the fallover, so the customer
  sees both options; without the explicit listing, an item with a specific
  method is not covered by the fallover.
- Overlapping selections simply union: there is no priority ranking between
  a category, manufacturer, product and custom-field match. Several methods
  per product are normal (service levels).

### Custom product field

Assign products to methods by a value stored on each product:

1. Add a nullable column to the products table, for example
   `ALTER TABLE products ADD COLUMN ship_group VARCHAR(32) NULL;`
   (use your `DB_PREFIX`).
2. Enter the column name in **Modules > zenX Elite Shipper > edit a method >
   Custom Product Field Name** (blank = off). Optionally set a friendly
   **Label**, and **Values** as `value=Title` pairs
   (e.g. `standard=Standard goods, bulky=Bulky goods`) so you can link a
   method to a value no product uses yet and see friendly titles; blank
   values are discovered from products in use.
3. On each method, link one or more values. Every product carrying a linked
   value is assigned automatically; values are read at quote time, so bulk
   imports and direct database updates take effect on the next quote.
   `NULL`/blank means unassigned.

The product edit page can set the value without core file edits; external
maintenance (imports, SQL) works equally well.

### Individual product rates in rate tables

`products_table_value[column]` as a rate prices the applicable products from
a numeric column on the products table:

```
<weight>*:products_table_value[ship_rate_us]</weight>
```

The rate is the sum over applicable products of that column's value ×
quantity. Use a different column in each region's table for per-destination
pricing (`ship_rate_us`, `ship_rate_ca`, `ship_rate_intl`). List the columns
you use in **Individual Rate Fields** (`column=Title` pairs) so the product
edit page offers a field for each; columns should be nullable numeric, and
a blank/`NULL` value counts as 0. The column must exist — a missing column
makes the method unavailable and is explained in debug output. Min/max and
the region's tax settings apply to the resulting rate as usual. (Elite
Shipper also has per-product fixed-rate fields on the product edit page —
see zenX extras.)

## Combinations

Checkout partitions the cart by coverage and offers **combinations** of
methods that together cover the whole cart, each totalled from its legs.
A multi-shipment option names every shipment, where it ships from and what
that shipment's shipping costs, one block per shipment separated by a
blank line — a bold heading with the shipment, where it ships from and
its price, then the service, processing and ETA indented under it, each
on its own line — with the combined total shipping up top (e.g. "2
shipments — Total shipping $6.01", then "Shipment 1 — from Our Store
(Springfield, IL) — $6.01" with "USPS Ground Advantage" indented
under it, then "Shipment 2 — from Vendor Warehouse (Shelbyville, IL) —
$0.00" with "Pickup at Vendor Warehouse" under it), with package-size
clutter left out of the combined title. The
price in the Rates column is that combined total. A pickup+pickup option
totals $0.00 and says so ("Both shipments are pickup — no shipping
charge") — that is two free pickups, not a free-shipping qualification. **Mixed Cart Combinations** (Modules > Shipping > zenX Elite
Shipper) controls how many: `curated` (default) keeps a short readable
list — the cheapest combination for each pickup/shipped pattern (two
shipments = at most pickup+pickup, shipped+pickup, pickup+shipped,
shipped+shipped), plus the fastest all-shipped combination when it arrives
sooner — instead of the full cross product of every store option times
every vendor option. `all` offers every viable combination. Single-shipment carts always show every service either way.
Example: a magazine covered by Standard and Express, plus a bookcase
covered only by Pallet, offers Standard+Pallet and Express+Pallet under
`all`; under `curated` the cheaper shipped pattern wins unless Express
arrives sooner. A combination is offered only if every item is covered and
every leg produces a rate (or an allowed message flag). If nothing covers
the cart, the customer sees the standard no-shipping-options outcome.
Estimator and checkout show identical quotes for the same cart and address.
When only some options in a mixed cart contain freight, the freight
delivery-location picker sits directly above the first freight option, so
freight options are under the picker and pickup/parcel options above it
are not governed by it; all-freight quotes keep it under the Available
Shipping Methods title.

## Regions

Regions inside a method are an **ordered list; the first region matching the
shipping address wins**, and later regions are fallbacks. Put specific
regions before general ones — a general region placed first permanently
shadows the specific ones after it. Insert above, delete, and move regions
up/down; moves change first-match results immediately. If no region matches,
that method cannot quote for its applicable products.

Each region has an admin title, a customer title (for `{region_title}`), a
definition, a rate table, and the region settings below.

### Address definitions

A definition is a comma-separated list of terms; any matching term puts the
address in the region, subject to negators:

- Whole country: `US`. Country groups: `US,CA,MX`.
- Country + postcode prefix: `GB:BT` matches postcodes starting `BT`;
  `US:980` matches ZIPs starting `980`.
- Country + postcode range: `US:980-994`, `GB:PA20-49`. Terms combine
  freely: `GB:IM,GB:GY,GB:JE,GB:TR21-25` or `US:75-79,MX`.
- Negators: `GB:!BT,GB` is the UK except BT postcodes. **Negators must come
  before the catch-all they carve out** — `GB,GB:!BT` never excludes,
  because the first matching term wins. Negated ranges work the same way:
  `US:!980-994,US`.
- Wildcard: `*` matches any address — the rest-of-world catch-all, as the
  last region. Country negators plus wildcard make an international region:
  `!US,!CA,*`.

Postcode comparison is per-country and only the relevant part is compared:
UK outward code (full-postcode matching needs the wildcard form, e.g.
`BT10 0**`), Canada first 3 characters, US first 5 (ZIP+4 ignored),
Netherlands digits only (letters in a definition never match), Portugal
first 4, Brazil ranges entered without the dash, Poland hyphen stripped,
Denmark/Italy/Latvia/Lithuania/Slovenia country prefixes ignored, Ireland
Dublin districts as text (`IE:Dublin 1`, `IE:Dublin`), Germany/Norway
leading zeros kept. Most other countries compare the full postcode or a
prefix/range of it (AT, AU, BE, BA, BG, HR, CZ, EE, FI, FR, GR, HU, IN, ID,
LV, LI, LT, MK, MY, NZ, PH, RO, RS, SK, ZA, ES, SE, CH, …).

### Geolocation regions

A region can instead be defined as **within a distance of the store**: set
the definition type to geolocation and enter the distance (miles for GB/US
stores, kilometres for AU; the unit is stored with the region). The store
location comes from your store shipping-address country + postcode; the
customer location from the shipping postcode. Coordinates live in the
`zenx_elite_shipping_postcode_geo` table (`country`, `postcode_prefix`,
`latitude`, `longitude`) and can be imported for your country; without
coordinates for a postcode the region simply does not match and debug
output says so. A blank or malformed customer postcode produces
postcode-format guidance, never a crash or free shipping. Mix geolocation
and address regions in one method freely — order still decides.

### Region settings

- **Tax class** for the region's shipping charge, and **rates include tax**:
  entered rates (and surcharges) are interpreted as tax-inclusive or
  tax-exclusive accordingly and converted for display and totals. **All
  methods that can combine for one address must share the same tax class**
  for the covering region; Elite Shipper does not detect mismatched
  combinations, so keep them consistent.
- **Limit inclusivity:** whether a band's upper limit includes its
  boundary value. **Exclusive:** the boundary hands over to the next band,
  so `0-11:usps,11-*:ups` needs no `11.01` — exactly 11 matches only the
  `11-*` band, and a `100-200` band covers 100.000 to 199.999.
  **Inclusive:** both ends count, so exactly 11 matches both `0-11` and
  `11-*` (carrier flags in both bands quote; the first flat rate wins);
  use an explicit `11.01-*` only under Inclusive when the boundary must
  belong to the first band alone. Regions converted from older data may
  show **Default (existing bands)** — upper limit included, lower limit
  excluded except 0 — kept so existing regions do not change until you
  pick Inclusive or Exclusive yourself.
- **Price including tax:** by default `<price>` and `<totalorderprice>`
  aggregates exclude product tax; turn this on to total product prices
  including tax before comparing with limits.
- **Maximum package weight:** applicable products are split into the least
  number of packages possible (packaging weight counts), and the rate table
  is applied per package using each package's weight. Quirk to know: when
  the rate basis is price or item count, each package is still priced from
  the **total** applicable price/count, not the package's contents. Live
  carrier legs quote per package and total. Package count/weights can be
  shown in the title (see Titles).
- **Packaging weights:** a table added to applicable weight **before** rating,
  per package, e.g. `0-4:0.3, *:5%` (0.3 up to weight 4, then 5% of product
  weight). Flat, percentage, flat+percentage, block and combination forms
  with min/max all work. Packaging weight counts toward package splitting,
  surcharge weight and the live-carrier quoted weight.
- **Surcharge / discount:** added to (or, negative, subtracted from) whatever
  rate the table produced; never applied when no band matched. Forms: a bare
  flat amount (`3.50`); or a table keyed by `<price>`, `<numitems>`,
  `<totalorderprice>`, `<shipping>` (the calculated rate — markup/discount
  percentages), `<weight>` (total package weight including packaging) or
  `<numpackages>` (package count; `250%` = 2.50 per package). Examples:
  `<shipping>*:1%+0.50</shipping>`, `<weight>*:8%</weight>`,
  `<numpackages>*:250%</numpackages>`, an extra-charge block table on
  price, or nested discount bands (`<price>0-150:<shipping>*:-15%</shipping>,150-*:<shipping>*:-25%</shipping></price>`).
  Entered tax-inclusive/exclusive per the region flag. The **surcharge
  title** must contain `{surcharge_amount}` and replaces the default
  `{surcharge_info}` wording.
- **Source country:** country parcels ship from for this calculator.
  Source **city/state/postcode** are set once per method in
  **Source (Ships From)** at the top of Method Configuration and apply to
  every region/calculator in that method; Copy Method duplicates them.
  There is no module-level Store Source setting — blank method source
  falls back only to Zen Cart's core shipping-origin ZIP/country.
  No street address is needed anywhere for the source: rating uses
  city/state/postcode/country only.


## Rate tables

A rate table is a comma-separated list of `limit:rate` bands wrapped in a
calculation tag. The tag chooses the aggregate the limits test:

- `<weight>…</weight>` — total weight of applicable products (per package
  when splitting).
- `<price>…</price>` — total price of applicable products (this method's
  shipment only). Use `<price>` for free-shipping thresholds
  (`<price>100-*:0</price>`): in a mixed cart a small shipment does not
  qualify just because another vendor's shipment pushes the whole cart
  over the threshold.
- `<numitems>…</numitems>` — count of applicable items.
- `<totalorderprice>…</totalorderprice>` — price of **all** products in the
  order, not just the applicable ones.
- `<length>…</length>` / `<width>…</width>` / `<height>…</height>` —
  contents dimensions in inches: longest, middle and shortest side,
  measured before Box Manager chooses a carton (own-box products use
  their own dimensions). With several packages each package is tested
  separately, like weight; a shipment-level freight table tests the
  largest dimension across its packages. Products with no dimensions
  entered never match a low dimension band — they fall through to an
  over-limit or catch-all band, so an envelope band cannot claim a
  product whose size is unknown.

Limits: a single number is a maximum (`10:2.50` = up to 10), `min-max` is a
range (`10-20:4.50`), and `*` is the catch-all (also as a range end,
`250-*:0`). Bands are tried in order and the **first matching band wins** —
keep them ascending, and remember a `*` band shadows everything after it. If
no band matches, the method is unavailable for that cart/address; a `0` rate
is different — that band ships free.

Quickstart patterns:

```
<weight>0-2:3.99,2-5:5.99,*:8.99</weight>
<price>0-50:4.99,50-100:2.99,100-*:0</price>
<numitems>1:2.50,2-5:4.50,*:7.50</numitems>
<totalorderprice>0-250:<weight>0-10:2.50,10-30:4.50</weight>,250-*:0</totalorderprice>
<length>0-11:usps,11.01-*:ups</length>
```

The last pattern sends contents up to 11 inches long by USPS — for
example a Priority Mail envelope — and longer contents by UPS, instead
of using a weight limit as a size proxy. (Carrier bands accumulate, so
`11-*` would also offer UPS at exactly 11 inches; `11.01-*` makes
exactly-11 USPS-only.) Nest the dimension tags to
test a full envelope fit, e.g.
`<length>0-12.5:<width>0-9.5:usps,9.51-*:ups</width>,12.51-*:ups</length>`.

The totalorderprice example is a **nested table**: the outer band's rate is a whole
inner table. Comma and colon placement around the nested table matters —
copy the shape exactly. Nesting also gates live carriers, e.g. carrier rate
under a price threshold and free over it.

### Flat, percentage and flat+percentage rates

- Flat: `20-30:2.50` charges 2.50 in that band.
- Percentage: `N%` of the aggregate. `<weight>*:125%</weight>` at weight 3
  charges 3 × 1.25 = 3.75; 15% of a 10-unit weight charges 1.50. On
  `<numitems>`, `125%` is 1.25 per item; on `<price>`, a percentage of the
  applicable subtotal.
- Flat+percentage, either order: `*:5.99+5%` at weight 20 charges
  5.99 + 1.00 = 6.99; `*:25%+2.99` works the same way round.

First matching flat band wins, e.g. `<price>50:2.50,100:1.50,*:0</price>`
charges 2.50 up to 50, 1.50 up to 100, then free.

### Block rates

`[blocksize:rate]` divides the aggregate into blocks, rounding a partial
block **up**: `<weight>*:[0.5:1.50]</weight>` at weight 1.25 is 3 blocks =
4.50. An exact multiple does not add a block. Blocks work on weight, price
and item count, and inside surcharges (e.g. an extra charge per 100 of value).

### Combination rates

A parenthesised band list is a cumulative tier rate; it is only evaluated
when the outer band matches:

- `<numitems>*:(1-5:8.99)(6-*:125%)</numitems>` at 12 items charges
  8.99 + 7 × 1.25 = 17.74 (first tier flat, excess per unit).
- `<weight>5-*:(5-10:150%)(10-30:125%)</weight>` at weight 16 charges
  10 × 150% + 6 × 125% = 22.50. The combination's own top limit caps
  applicability: above 30 this band gives no rate.
- Inner rates may be flat, percentage, flat+percentage or block, and both
  components accumulate per tier:
  `<weight>*:(10:4.99+50%)(10-*:25%+2.99)</weight>` at weight 16 charges
  14.48. Nested tables are not allowed inside a combination.

### Minimum and maximum

Append `min X` and/or `max X` to any rate — flat, percentage, block,
combination, individual-rate or live carrier flag:

```
<price>*:15% min 6</price>
<weight>*:ups min 8.50</weight>
<numitems>*:(1-5:8.99)(6-*:125%) max 130</numitems>
```

`ups min 8.50` floors that carrier's live rates at 8.50. Min/max applies to
the rate itself; the region surcharge is added afterwards.

### Contact flags

- `contact` as the rate: the customer cannot check out and is shown a
  contact-the-store message instead of a rate. One applicable item hitting
  the band triggers it for the combination. Use it for awkward products or
  quantity ceilings: `<numitems>101-*:contact</numitems>`, or
  `<weight>0-149.99:contact,150-*:freight</weight>` (contact under 150,
  freight at 150 and up).
- `contact_after_order`: checkout completes with **$0 shipping for that
  leg** and the customer is told to contact the store after ordering to
  arrange shipping. Review such orders before shipping — the $0 is a
  placeholder, not free shipping. Example:
  `<numitems>3:contact_after_order</numitems>` inside a wider table.
- Numbered variants `contact1`, `contact2`, … and `contact_after_order1`, …
  each use their own language-file message
  (`MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_CONTACT_STORE1`,
  `…_TEXT_CONTACT_STORE_AFTER_ORDER1`, …); a missing define falls back to
  the standard message. Messages support `%1$s` store name and `%2$s` phone
  phrase. Staff admin/POS sessions complete a contact shipment as
  contact-after-order so phone orders can be taken.

### Live carrier flags

`ups`, `fedex`, `usps` and `freight` as the rate live-quote the applicable
products from that carrier. The **Rate Source** switch in
Modules > Shipping > zenX Elite Shipper chooses where live parcel rates
come from: `direct` rates with your own UPS/FedEx/USPS credentials, or
`shipstation` rates through ShipStation v2 with your ShipStation API key
and the carriers connected in ShipStation (quote only — no label is
bought). Methods, regions, rate tables, selected services and each
method's Source city/state/postcode work the same either way; flip the
switch and the same cart re-quotes from the other source. `freight`
flags use the bundled Freightquote calculator. One matching leg
triggers the lookup for that leg. Each returned service becomes a separate
checkout option with the service name appended (or placed with
`{method_extra_title}`), filtered to the services selected for the region;
debug output lists services returned but filtered out. Carrier flags compose
with everything else: nesting (carrier under a threshold, free over it),
min/max, surcharge/discount on the returned rate, packaging weight in the
quoted weight, and per-package quoting under maximum-package splitting.

## Titles

By default a method renders as just its title — no plugin name, no
parenthesised total (the rate column / checkout total already shows the
price); when the rate is weight-based or uses percentage/combination
rates, a calculation description is appended: `Title (calc-desc)`. Tag
`{method_total}` explicitly if you want the total inside the title. Flat price-based rates show no
calc description.

**Placement tags** in the customer title (or title templates) position the
dynamic pieces yourself:

- `{method_total}` — currency-formatted method total.
- `{rate_calc_desc}` — how the rate was built, per item/package; with
  package splitting it shows the per-package breakdown.
- `{surcharge_info}` — the surcharge/discount line (region custom title if
  set, else the language-file default; `{surcharge_amount}` inside that
  title takes the amount).
- `{region_title}` — the matched region's customer title; removed cleanly
  when the region has none.
- `{package_weights_desc}` — package count and weights only, instead of the
  full calc description.
- `{method_extra_title}` — the live carrier service name; appended by
  default, positioned by this tag when present.

**Switch-off rule:** once a title uses any of `{method_total}`,
`{rate_calc_desc}`, `{surcharge_info}`, `{package_weights_desc}` or
`{method_extra_title}`, the default layout no longer applies — tag every
piece you want, or it disappears. (That is also how you hide the calc
description: tag only `{method_total}`.) `{region_title}` alone does not
trigger the switch-off.

Descriptions are HTML in the title, always with placement tags so the total
is not appended after the description, e.g.
`Standard {method_total}<br>2–3 business days`.

Base templates live in the shipping language file (combination, single
method, per-product/attribute, rate-calc, surcharge and package wording);
override them from your template language folder, or set Method Title
Template / Combination Title Template in the module settings. Keep overrides
merged when upgrading so new defines are not missing. The overall module
title must be non-empty or Zen Cart hides the module at checkout — Elite
Shipper defaults it to a generic shipping label. Non-ASCII (UTF-8) titles
are supported when your store has UTF-8 enabled.

**Date/time specifiers** in titles are substituted with the expected
shipping date/time of scheduled methods: `%a` `%A` (weekday short/full),
`%b` `%B` (month short/full), `%d` (day), `%H` (hour), `%M` (minute), `%r`
(time), `%Y` (year), with locale-aware names. Example:
`Saturday delivery %A %d %B {method_total}`.

## Scheduling

Per method, **availability** decides when the method is offered:

- **Always available** (default).
- **Once only:** optional start date/time (default now) and a required end
  date/time; offered only inside the window.
- **Recurring weekly, start + cut-off:** offered only in that weekly window,
  e.g. Monday 00:00 to Thursday 16:00 for a next-day service, or Thursday
  16:00 to Friday 16:00 for Saturday delivery.
- **Recurring weekly, cut-off only:** repeats every week and, with shipping
  scheduling, is offered for several future weeks at once.

**Shipping scheduling** (once-only and recurring methods) sets the expected
shipping date/time: a single date/time for once-only, a weekly shipping
day/time for recurring, and for cut-off-only methods a **number of weeks to
show** — the method repeats as separate checkout options, one per week, and
the customer picks the week. Use date specifiers in the title so instances
are distinguishable on the order; the chosen shipping date/time is recorded
with the order.

**Usage limit:** the maximum completed orders using the method within its
availability period (0 = unlimited). Once-only: over the whole window.
Start+cut-off: per weekly window. Cut-off-only: per week instance — a full
week disappears while other weeks remain. Usage is recorded when an order
completes.

All scheduling is evaluated in store time: **Server Time Compensation
(hours)** offsets raw server time when your server clock differs from store
time (0 = they match; no effect when scheduling is unused).

## Debug output and test quoting

**Debug Output** (`off` / `on` / `extended`) in the module settings renders
an explanation of quoting decisions on the shipping estimator and shipping
step only — never on payment or confirmation, and never with credentials.
Extended debug explains, per method and region, why it matched or not, which
band applied, package splits, surcharges, contact flags, combinations and
carrier services returned but filtered out, and surfaces module-level setup
errors such as missing tables or an invalid store postcode for geolocation.
Turn it off on a live store: output before redirects can create
`myDebug-*.log` files.

The **admin test quote** in Modules > zenX Elite Shipper explains applicable
methods/regions/rates/contact/combinations for a cart
and address you enter, without placing an order. Rate tables and region
definitions are validated on save with field-level errors where possible,
but illogical combinations remain possible — the test quote and debug output
are your diagnostic tools, and a malformed configuration makes the method
unavailable rather than breaking checkout.

### Staging test checklist

Run through this on a staging copy before enabling on a live store:

- [ ] Clean install (and upgrade from zenX Shipping, if applicable) with a
      clean debug folder; check for `myDebug` files after install, after
      opening Modules > zenX Elite Shipper, and after a test quote.
- [ ] One method per feature area quotes as expected: specific selection,
      fallover, fallover + explicit listing, custom-field assignment,
      attribute-bound product.
- [ ] Mixed cart names each shipment's origin and per-shipment shipping
      price with the combined total shipping up top (pickup+pickup reads
      $0.00 with both shipments pickup); a free-shipping threshold on
      `<price>` is not met by another shipment's value
      (curated patterns by default; every viable combination with
      Mixed Cart Combinations = all); removing the only method covering
      one item removes its combinations. Freight picker sits above the
      first freight option in a mixed cart.
- [ ] Regions: specific-before-general (`GB:EX` before `GB`), postcode
      ranges and boundaries, negators before catch-alls, `!US,!CA,*`,
      geolocation inside/outside the radius.
- [ ] Rate tables: flat/percentage/flat+percentage/block/combination
      arithmetic, min/max including on a carrier flag, nested tables,
      no-band-matches hides the method, `0` ships free.
- [ ] `contact` blocks checkout; `contact_after_order` completes at $0 for
      that leg; numbered messages render.
- [ ] `products_table_value[column]` per region, quantities, blank values.
- [ ] Tax: rates-include-tax on/off, tax classes consistent across
      combinable methods, price-including-tax boundary, order tax lines.
- [ ] Packaging weights and maximum package weight: package count, per-
      package pricing, price/numitems total-basis quirk, carrier per-package
      totals, title package description.
- [ ] Surcharge/discount forms (`<shipping>`, `<weight>`, `<numpackages>`,
      flat, nested discount), custom surcharge title with
      `{surcharge_amount}`.
- [ ] Titles: placement tags, switch-off rule, HTML description, region
      title, carrier extra title, date specifiers, estimator = checkout =
      order/email/admin displays.
- [ ] Scheduling: once-only window boundaries, weekly start/cut-off,
      cut-off-only weeks-to-show instances, usage limit reached, server-time
      compensation, chosen date recorded on the order.
- [ ] Carriers: direct UPS/USPS/FedEx/Freightquote in sandbox per carrier, verify
      services/source/residential/pickup/declared-value behaviour, then
      production; a flag with no credentials yields no rate; carrier
      failure hides only that leg; debug shows no credentials. Freight
      flag with no calculator configured yields no rate.
- [ ] Permissions: restricted admin profile with the utility grants can
      configure; without them, clean access-denied. Product edit page
      fields save and copy correctly.
- [ ] Disable the module: no quotes, no errors. Re-enable: configuration
      intact.

## Upgrade / reinstall

Back up first, then use Plugin Manager upgrade/install as prompted. Schema
repair is idempotent and preserves merchant configuration, zenX tables and
product shipping data. Merge any language-file overrides so new defines are
present.

## Uninstall

1. Modules > Shipping: remove **zenX Elite Shipper** (this deletes its
   settings, credentials included).
2. Modules > Plugin Manager: uninstall **zenX Elite Shipper**. That
   deregisters the admin page and profile registration, removes the
   module from the installed-shipping-modules list, and deletes any remaining
   `MODULE_SHIPPING_ZENXELITESHIPPER_*` configuration (including direct-carrier
   credentials).

By design, uninstall **keeps merchant shipping data** so an accidental
uninstall does not destroy your setup: the mirror tables (methods, regions,
carrier configs, method selections, postcode geolocation, method usage) and
the product columns/data remain, and reinstalling reconnects to them. Settings and credentials must be
re-entered after a reinstall.

### Complete removal / purge (only if you truly want the data gone)

Back up first. After uninstalling as above, delete the plugin folders
`zc_plugins/ZenxEliteShipper/` (and `zc_plugins/ZenxShipping/` if still
present) and run SQL like the following, replacing `PREFIX_` with your Zen
Cart `DB_PREFIX` (often blank, in which case remove `PREFIX_` entirely):

```sql
DROP TABLE IF EXISTS
 PREFIX_zenx_elite_shipping_methods, PREFIX_zenx_elite_shipping_regions,
 PREFIX_zenx_elite_shipping_carrier_configs,
 PREFIX_zenx_elite_shipping_method_selections,
 PREFIX_zenx_elite_shipping_postcode_geo, PREFIX_zenx_elite_shipping_method_usage,
 PREFIX_zenx_elite_shipping_boxes,
 PREFIX_zenx_elite_shipping_address_classifications;
DELETE FROM PREFIX_configuration
 WHERE configuration_key LIKE 'MODULE_SHIPPING_ZENXELITESHIPPER_%'
    OR configuration_key LIKE 'MODULE_ORDER_TOTAL_SHIPPING_INSURANCE_%';
DELETE FROM PREFIX_admin_pages_to_profiles
 WHERE page_key IN ('modulesZenxEliteShipper', 'toolsZenxEliteShipper',
                    'toolsZenxShipping');
DELETE FROM PREFIX_admin_pages
 WHERE page_key IN ('modulesZenxEliteShipper', 'toolsZenxEliteShipper',
                    'toolsZenxShipping');
```

Pre-mirror tables (`_tag_methods`, `_origins`, `_processing`, `_boxes`,
`_auto_tag_log`, `_localities`) and product columns from earlier versions
are retained on upgrade; drop them only when nothing else uses them. Any
custom product field / individual-rate columns you created are yours.

**WARNING — never drop stock Zen Cart columns.** `products_length`,
`products_width`, `products_height`, `product_ships_in_own_box` and
`product_is_always_free_shipping` are standard Zen Cart 2.x product fields
that core reads and writes. They are **not** part of this purge. Dropping
them deletes every product's dimensions and breaks product saves in the
admin.

This purge permanently deletes Elite Shipper setup data; it does not delete
Zen Cart orders, products or customers.

## Always Free Shipping / Never Free Shipping checkboxes

The product edit page carries two checkboxes under the custom product field:

- **Always Free Shipping** — the product ships at $0 on a free-shipping method (a method whose title says free, not "not free", with a zero flat rate in a region table), whatever the cart total or its method assignment.
- **Never Free Shipping** — the product is never covered by a $0 free-shipping rate and never counts toward a free-shipping threshold; it quotes its carrier method instead. Pickup/local $0 methods still apply, so collecting it yourself is still free.

Mixed carts split automatically: eligible items can still qualify for free shipping on their own while never-free items quote carrier rates. The flags are stored in the shared `product_is_always_free_shipping` column (1 = always free, 3 = never free, 0 = neither), so values set by zenX Shipping or core carry over. Turn the whole behaviour off with **Modules > Shipping > zenX Elite Shipper > Honour Always/Never Free Shipping Product Flags = False**.

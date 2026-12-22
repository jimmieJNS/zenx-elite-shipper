# zenX Elite Shipper

**Version:** v1.1.4. **Requires:** Zen Cart 2.2.0–2.2.2 and PHP 8.0 or newer.
**Support thread:** https://www.zen-cart.com/threads/207576


> **Declared value, not zenX insurance:** Elite has no zenX Shipping Insurance module and adds no insurance premium or order-total charge of its own. A declared value (module setting blank = none, a number = per package, `subtotal` = package share of the shipment subtotal; per-region carrier field blank = inherit the module setting) is passed to the carrier (ShipStation `insured_value`, or direct UPS/FedEx/USPS declared value). If the carrier charges a declared-value fee, that fee is part of the carrier rate returned and is included in the shipping rate shown — it is not a separate zenX charge.

Complete method/region shipping configuration for Zen Cart, with a classic
method-and-region configuration model. Define unlimited ordered
shipping **methods**, each covering selected products, each with ordered
**regions** pricing their share of the cart from a **rate table**; checkout
offers **combinations** of methods covering the whole cart — multi-shipment
carts name every shipment, where it ships from and what that shipment's
shipping costs (with the combined total shipping up top), curated to the cheapest
pickup/shipped pattern per shipment by default (Mixed Cart Combinations = all
restores every viable combination).
Live rates come from the built-in direct **UPS, USPS and FedEx calculators**,
invoked by putting `ups`, `usps` or `fedex` in a rate table and configured
per method (Source city/state/postcode) and per region (source country, services to quote for, pickup/drop-off
type, account vs list rates) with your own carrier credentials. Quote only:
no label purchase, tracking, or freight booking.

Full documentation: **INSTRUCTIONS.md** (also INSTRUCTIONS.html).

## What it does

- **Methods** — unlimited, ordered, numbered; admin title + customer title
  (HTML allowed, placement tags `{method_total}`, `{rate_calc_desc}`,
  `{surcharge_info}`, `{region_title}`, `{package_weights_desc}`,
  `{method_extra_title}`, date/time specifiers for scheduled methods);
  insert/copy/delete; **Source (Ships From)** city/state/postcode per
  method (duplicated by Copy Method; no module-level source setting;
  no street address needed).
- **Product selection** — category, manufacturer, product/attribute set, or
  custom product field value; **fallover** methods cover everything not
  assigned elsewhere (and may also explicitly list products); mixed-cart
  method combinations naming each shipment's origin, curated by default.
- **Regions** — ordered, first match wins; address matching (country ISO
  codes, `country:postcode` prefixes and ranges, negators, rest-of-world
  `*`) or distance-from-store geolocation; per-region tax class,
  rates-include-tax, limit inclusivity, price-including-tax totalling,
  maximum weight per package with least-packages splitting, packaging-weight
  table, surcharge/discount table with custom title, calculator source
  country. Source city/state/postcode live on the method, not the module.
- **Rate tables** — `<weight>` / `<price>` / `<numitems>` /
  `<totalorderprice>` / `<length>` / `<width>` / `<height>`, nestable;
  flat, percentage, flat+percentage, block
  `[size:rate]`, combination `(band:rate)(band:rate)`; `min`/`max` on any
  rate; `contact` blocks checkout, `contact_after_order` completes at $0 for
  that leg (numbered messages supported); live flags `ups` / `usps` /
  `fedex`; individual rates via `products_table_value[column]` with
  per-region columns. Free shipping is a zero rate; markup/handling/
  extra charges are region surcharge tables.
  Dimension tables test contents size in inches (longest / middle /
  shortest side, before Box Manager carton choice), e.g.
  `<length>0-11:usps,11.01-*:ups</length>` for a Priority Mail envelope;
  nest length/width/height for a full fit test. Missing product
  dimensions never match a low dimension band.
- **Scheduling** — availability (always / once-only / recurring weekly),
  shipping scheduling with weeks-to-show instances, method usage limits on
  completed orders, server-time compensation, debug output (off/on/extended)
  explaining quoting decisions.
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
- **Freight follows Rate Source** — `freight` in a rate table quotes LTL
  from the same source as parcel: **direct** = the built-in Freightquote
  (Navisphere) calculator (Direct Freightquote Client ID, Client Secret
  and Customer Code in the module settings, sandbox first);
  **shipstation** = the freight provider connected in ShipStation
  (ShipStation API key + ShipStation Freight settings). Freight class,
  liftgate, delivery location and carrier SCACs are configured per
  region either way. Quote only — no freight is booked. Freight tables
  evaluate on total shipment weight, even when cartons ship in their
  own boxes. An optional **Freight Calculator Class** override can
  replace freight rating for both sources.

**Units Per Pallet:** freight pallet counts read the
`products_pallet_qty` product column. You do not need a separate
plugin for it: the Elite installer adds that column automatically
when it is missing, and Elite shows a **Units Per Pallet** field on
the admin product edit page. If you already use **zenX Product
Fields** or **Numinix Product Fields**, that plugin provides the
same field (same column, same label) and Elite leaves it to that
plugin — values you already entered are used as-is.

There is no aggregator account, vendor-origin routing, pickup-address list,
free-shipping rule, zenX insurance module, or demo mode in this package —
methods, regions and rate tables express the shipping offer.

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

1. Back up files and database.
2. Copy `ZenxEliteShipper` into `zc_plugins/`
   (`zc_plugins/ZenxEliteShipper/v1.1.4/`).
3. **Modules > Plugin Manager:** install **zenX Elite Shipper**. This creates
   the mirror tables (`zenx_elite_shipping_methods`, `_regions`,
   `_carrier_configs`, `_method_selections`, `_postcode_geo`,
   `_method_usage`, `_boxes`, with your `DB_PREFIX`), registers
   **Modules > zenX Elite Shipper**, and adds the configured custom product
   field / individual-rate columns and the `products_pallet_qty`
   (Units Per Pallet) column when missing.
4. **Modules > Shipping:** install **zenX Elite Shipper** (code
   `zenxeliteshipper`); it ships disabled with blank carrier credentials. Enter
   direct UPS/USPS/FedEx/Freightquote credentials (sandbox mode first), or a
   ShipStation API key with Rate Source = shipstation, for any carrier
   flags you use, build methods in **Modules > zenX Elite Shipper**, and
   test before enabling. A carrier flag with no credentials yields no rate.
5. Set **Configuration > Shipping/Packaging > Maximum package weight** very
   high so Zen Cart does not pre-split orders before Elite Shipper quotes;
   per-region maximum package weight governs splitting. Store country +
   postcode must be valid for geolocation regions.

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
settings. Rate tables using `freight` follow Rate Source too: direct
needs Direct Freightquote credentials, shipstation needs a freight
provider connected in ShipStation, or they yield no rate. Methods that relied on features Elite
does not have (pickup offers, free-shipping rules, bulk-carton or freeze
rules, delivery dates) should be re-expressed as methods/regions/rate
tables — for example a `<numitems>0-3:contact,4-*:freight</numitems>`
band. Test-quote before enabling on a live store, and disable whichever
module you are not using so customers see one set of rates.

## Rate tables in 30 seconds

```
<weight>0-2:3.99,2-5:5.99,*:8.99</weight>
<price>50:2.50,100:1.50,*:0</price>
<numitems>*:(1-5:8.99)(6-*:125%)</numitems>
<weight>0-149.99:contact,150-*:freight</weight>
<totalorderprice>0-250:<weight>0-10:2.50,10-30:4.50</weight>,250-*:0</totalorderprice>
<weight>*:ups min 8.50</weight>
<weight>*:products_table_value[ship_rate_us]</weight>
```

First matching band wins; no matching band = method unavailable; `0` = free.
Percentage rates are of the aggregate (`125%` of weight 3 = 3.75), blocks
round up (`[0.5:1.50]` at 1.25 = 4.50), combinations tier cumulatively
(12 items above = 17.74). Full syntax, regions, scheduling, titles, tax,
packaging and surcharges: INSTRUCTIONS.md.

## Upgrade / reinstall

Back up first, then Plugin Manager upgrade/install. Schema repair is
idempotent and preserves configuration and data. Merge language overrides.

## Uninstall

1. Modules > Shipping: remove **zenX Elite Shipper** (deletes its settings,
   credentials included).
2. Modules > Plugin Manager: uninstall **zenX Elite Shipper** (deregisters
   the admin page/profile access and deletes remaining
   `MODULE_SHIPPING_ZENXELITESHIPPER_*` configuration).

Uninstall **keeps merchant shipping data** by design: the mirror tables and
product columns/data remain, and reinstalling reconnects to them. Settings/credentials must be
re-entered after reinstall.

### Complete removal / purge (only if you truly want the data gone)

Back up first. After uninstalling, delete `zc_plugins/ZenxEliteShipper/`
and run, replacing `PREFIX_` with your `DB_PREFIX` (often blank — then
remove `PREFIX_` entirely):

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
are retained on upgrade; drop them only when nothing else uses them, and
never drop stock Zen Cart product columns.

Always/Never Free Shipping: product-edit checkboxes (shared `product_is_always_free_shipping` column, 1 = always free, 3 = never free) are honoured by default — always-free products ride a free-shipping method at $0 whatever the total/assignment, never-free products are never covered by a $0 free rate (pickup/local exempt), mixed carts split. Setting: Honour Always/Never Free Shipping Product Flags.

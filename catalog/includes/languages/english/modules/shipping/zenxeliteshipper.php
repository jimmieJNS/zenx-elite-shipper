<?php
/**
 * @license GNU General Public License v2.0
 * Legacy language file; values mirror lang.zenxeliteshipper.php.
 */
define('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_TITLE', 'zenX Elite Shipper');
define('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_DESCRIPTION', 'zenX Elite Shipper: unlimited ordered shipping methods with product selection by category, manufacturer, product/attribute set or custom product field value, fallover methods, ordered first-match regions (address matching or distance-from-store), per-region rate tables, tax, packaging weights and surcharges, availability/shipping scheduling with usage limits, and live UPS/USPS/FedEx carrier calculators (direct carrier credentials or ShipStation, per the Rate Source switch) and a bundled Freightquote LTL calculator invoked by rate-table flags.');
define('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_WAY', 'Parcel');
define('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_ERROR', 'Shipping rates are unavailable for this order right now. Please contact us for a shipping quote.');
// Rate-table "contact" flag: shown instead of a rate, checkout
// blocked. %1$s = store name, %2$s = " at <phone>" or empty.
// Numbered flag contact1 uses ..._TEXT_CONTACT_STORE1 if defined.
define('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_CONTACT_STORE', 'Please contact %1$s%2$s for a personal shipping arrangement before completing your order.');
// Rate-table "contact_after_order" flag: order completes at $0
// shipping for that shipment, this message is the method title.
// Numbered flag uses ..._TEXT_CONTACT_STORE_AFTER_ORDER1.
define('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_CONTACT_STORE_AFTER_ORDER', 'Please contact %1$s%2$s after completing your order to finalise shipping arrangements and costs.');

// Weight unit for rate-calculation / package-weight descriptions.
define('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_WEIGHT_UNIT', 'lb');
define('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_CURRENCY_SYMBOL', '$');
define('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_SURCHARGE', 'Surcharge: {surcharge_amount}');
define('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_METHOD_TEMPLATE', '{method_title}');
define('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_COMBINATION_TEMPLATE', '{method_title}');
define('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_RATE_CALC_TEMPLATE', '({rate_calc_desc})');
define('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_PACKAGE_WEIGHTS_TEMPLATE', '({package_weights_desc})');
define('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_GEO_UNAVAILABLE', 'Distance-based shipping is unavailable for this address right now. Please contact us for a shipping quote.');
define('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_DEBUG', 'Debug');
define('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_PACKAGE', 'Package: %s');
define('MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_PROCESSING', 'Processing: %d %s | Ready by %s');

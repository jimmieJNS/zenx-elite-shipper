<?php
/**
 * @license GNU General Public License v2.0
 */
$define = [
    'MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_TITLE' => 'zenX Elite Shipper',
    'MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_DESCRIPTION' => 'zenX Elite Shipper: unlimited ordered shipping methods with product selection by category, manufacturer, product/attribute set or custom product field value, fallover methods, ordered first-match regions (address matching or distance-from-store), per-region rate tables, tax, packaging weights and surcharges, availability/shipping scheduling with usage limits, and live UPS/USPS/FedEx carrier calculators (direct carrier credentials or ShipStation, per the Rate Source switch) and a bundled Freightquote LTL calculator invoked by rate-table flags.',
    'MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_WAY' => 'Parcel',
    'MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_ERROR' => 'Shipping rates are unavailable for this order right now. Please contact us for a shipping quote.',
    // Rate-table "contact" flag: shown instead of a rate and the
    // customer cannot check out. %1$s = store name,
    // %2$s = " at <phone>" (empty when no phone is configured).
    // A numbered flag (contact1) uses ..._TEXT_CONTACT_STORE1
    // when defined here, otherwise this base message.
    'MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_CONTACT_STORE' => 'Please contact %1$s%2$s for a personal shipping arrangement before completing your order.',
    // Rate-table "contact_after_order" flag: the order completes
    // with $0 shipping for that shipment and this message as the
    // shipping method title. Numbered flag
    // (contact_after_order1) uses
    // ..._TEXT_CONTACT_STORE_AFTER_ORDER1 when defined.
    'MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_CONTACT_STORE_AFTER_ORDER' => 'Please contact %1$s%2$s after completing your order to finalise shipping arrangements and costs.',
    // Weight unit shown in rate-calculation / package-weight
    // descriptions. Change to match the store weight unit
    // (for example 'kg'); rates themselves use that unit.
    'MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_WEIGHT_UNIT' => 'lb',
    'MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_CURRENCY_SYMBOL' => '$',
    // Default surcharge/discount line when a region has a
    // surcharge but no custom surcharge title. The amount is
    // placed at {surcharge_amount}.
    'MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_SURCHARGE' => 'Surcharge: {surcharge_amount}',
    // Title templates (placement tags are substituted by the
    // module; a method title using placement tags overrides
    // the single-method template layout).
    'MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_METHOD_TEMPLATE' => '{method_title}',
    'MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_COMBINATION_TEMPLATE' => '{method_title}',
    'MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_RATE_CALC_TEMPLATE' => '({rate_calc_desc})',
    'MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_PACKAGE_WEIGHTS_TEMPLATE' => '({package_weights_desc})',
    'MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_GEO_UNAVAILABLE' => 'Distance-based shipping is unavailable for this address right now. Please contact us for a shipping quote.',
    'MODULE_SHIPPING_ZENXELITESHIPPER_TEXT_DEBUG' => 'Debug',
];
return $define;

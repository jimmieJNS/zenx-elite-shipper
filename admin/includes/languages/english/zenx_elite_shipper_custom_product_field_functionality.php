<?php
/**
 * zenX Elite Shipper — custom product field / individual rate
 * functionality definitions.
 *
 * Custom product field: name the products-table column in Modules >
 * zenX Elite Shipper (applicable products section of any method).
 * Values already in use on products are offered automatically; list
 * predefined values below to link a method to a value no product
 * uses yet, and to give values friendly titles. The selector label
 * is the column name until TEXT_ZENX_ELITE_CUSTOM_FIELD_LABEL (or
 * the module's Custom Product Field Label setting) overrides it.
 *
 * Individual rates: list nullable numeric products-table columns
 * below to show a textfield for each at the bottom of the product
 * edit page. A region table of rates can then return
 * products_table_value[column] as the rate; different regions may
 * name different columns for per-destination individual rates.
 *
 * @license GNU General Public License v2.0
 */

if (!defined('TEXT_ZENX_ELITE_CUSTOM_FIELD_LABEL')) {
    define('TEXT_ZENX_ELITE_CUSTOM_FIELD_LABEL', '');
}

/** Predefined custom-field values: value => display title. */
$zenx_elite_custom_field_values = [
    // 'standard' => 'Standard goods',
    // 'bulky' => 'Bulky goods',
];

/** Individual rate fields: products-table column => field title. */
$zenx_elite_individual_rate_fields = [
    // 'ship_rate_us' => 'Individual Rate — US',
    // 'ship_rate_ca' => 'Individual Rate — Canada',
];

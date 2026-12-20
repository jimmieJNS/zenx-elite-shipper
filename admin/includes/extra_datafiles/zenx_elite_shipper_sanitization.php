<?php
/**
 * zenX Elite Shipper AdminRequestSanitizer registration.
 * Method/region text fields (titles with HTML and placement tags,
 * tables of rates, region definitions, surcharge titles) are kept
 * out of the sanitizer's strict htmlspecialchars() default so they
 * save exactly as typed; the admin page still decodes entities and
 * validates syntax before saving. Scoped to the configuration page
 * and the product page (custom-field dropdown / individual rates).
 *
 * @license GNU General Public License v2.0
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
if (class_exists('AdminRequestSanitizer')) {
    $zenxEliteSanitizer = AdminRequestSanitizer::getInstance();
    if (method_exists($zenxEliteSanitizer, 'addComplexSanitization')) {
        $page = ['sanitizerType' => 'PRODUCT_DESC_REGEX',
            'method' => 'post', 'pages' => ['zenx_elite_shipper']];
        // regions[...] is nested three levels deep
        // (regions[i][carrier][ups][services][]). The built-in
        // PRODUCT_DESC_REGEX filter only walks one level, so it
        // replaced each nested array with the string "Array" and
        // calculator settings silently never saved. Leave the
        // whole array alone; the page validates every field.
        $nested = ['sanitizerType' => 'NULL_ACTION',
            'method' => 'post', 'pages' => ['zenx_elite_shipper']];
        $product = ['sanitizerType' => 'PRODUCT_DESC_REGEX',
            'method' => 'post', 'pages' => ['product']];
        $zenxEliteSanitizer->addComplexSanitization([
            // Method Configuration page (region fields are nested
            // under regions[...]; the page decodes entities itself).
            'admin_title' => $page,
            'method_title' => $page,
            'custom_field_name' => $page,
            'regions' => $nested,
            'sel_category' => $page,
            'sel_manufacturer' => $page,
            'sel_product' => $page,
            'sel_custom' => $page,
            'availability_start' => $page,
            'availability_end' => $page,
            'shipping_datetime' => $page,
            'geo_import' => $page,
            // Product edit page.
            'zenx_custom_field_value' => $product,
        ]);
    }
    unset($zenxEliteSanitizer);
}

<?php
/**
 * zenX Elite Shipper — admin setting dropdowns.
 *
 * Direct-carrier settings whose values come from a fixed list
 * (services, pickup/drop-off type, residential default) are
 * dropdowns on Modules > Shipping > zenX Elite Shipper, never
 * hand-typed codes. The stored values are unchanged: services
 * stay a comma-separated code list, pickup/residential stay the
 * same single tokens the rating code already reads.
 *
 * @license GNU General Public License v2.0
 */

if (!function_exists('zenx_elite_cfg_service_options')) {
    /** code => label, per carrier (mirrors the per-region panels). */
    function zenx_elite_cfg_service_options($carrier)
    {
        $options = [
            'ups' => [
                'ups_ground' => 'UPS Ground',
                'ups_ground_saver' => 'UPS Ground Saver',
                'ups_3_day_select' => 'UPS 3 Day Select',
                'ups_2nd_day_air' => 'UPS 2nd Day Air',
                'ups_2nd_day_air_am' => 'UPS 2nd Day Air A.M.',
                'ups_next_day_air_saver' => 'UPS Next Day Air Saver',
                'ups_next_day_air' => 'UPS Next Day Air',
                'ups_next_day_air_early' => 'UPS Next Day Air Early',
                'ups_standard' => 'UPS Standard',
                'ups_worldwide_expedited' => 'UPS Worldwide Expedited',
                'ups_worldwide_express' => 'UPS Worldwide Express',
                'ups_worldwide_express_plus' => 'UPS Worldwide Express Plus',
                'ups_worldwide_saver' => 'UPS Worldwide Saver',
            ],
            'fedex' => [
                'fedex_ground' => 'FedEx Ground',
                'fedex_home_delivery' => 'FedEx Home Delivery',
                'fedex_ground_economy' => 'FedEx Ground Economy',
                'fedex_express_saver' => 'FedEx Express Saver',
                'fedex_2_day' => 'FedEx 2Day',
                'fedex_2_day_am' => 'FedEx 2Day A.M.',
                'fedex_standard_overnight' => 'FedEx Standard Overnight',
                'fedex_priority_overnight' => 'FedEx Priority Overnight',
                'fedex_first_overnight' => 'FedEx First Overnight',
                'fedex_international_economy' => 'FedEx International Economy',
                'fedex_international_priority' => 'FedEx International Priority',
                'fedex_international_first' => 'FedEx International First',
            ],
            'usps' => [
                'usps_ground_advantage' => 'USPS Ground Advantage',
                'usps_priority_mail' => 'USPS Priority Mail',
                'usps_priority_mail_express' => 'USPS Priority Mail Express',
                'usps_first_class_mail' => 'USPS First-Class Mail',
                'usps_media_mail' => 'USPS Media Mail',
                'usps_library_mail' => 'USPS Library Mail',
                'usps_priority_mail_international'
                    => 'USPS Priority Mail International',
                'usps_priority_mail_express_international'
                    => 'USPS Priority Mail Express International',
                'usps_first_class_package_international'
                    => 'USPS First-Class Package International',
            ],
        ];
        return $options[strtolower((string)$carrier)] ?? [];
    }
}

if (!function_exists('zen_cfg_zenx_elite_services')) {
    /**
     * Multi-select dropdown for Direct <Carrier> Services.
     * set_function form: zen_cfg_zenx_elite_services('ups',
     * modules.php appends "<stored value>", "<configuration key>").
     * Saving posts configuration[KEY][]; core implodes the array
     * with ', ' and strips the trailing ', --none--' marker, so
     * the stored comma list is exactly what it was as typed text.
     * Codes already stored but not in the known list are kept as
     * selected options so a save never silently drops them.
     */
    function zen_cfg_zenx_elite_services($carrier, $value, $key = '')
    {
        $selected = [];
        foreach (explode(',', strtolower((string)$value)) as $code) {
            $code = trim(explode('=', trim($code), 2)[0]);
            if ($code !== '' && $code !== '--none--') {
                $selected[] = $code;
            }
        }
        $options = zenx_elite_cfg_service_options($carrier);
        foreach ($selected as $code) {
            if (!isset($options[$code])) {
                $options[$code] = $code;
            }
        }
        $name = 'configuration[' . $key . '][]';
        $html = '<select name="'
            . htmlspecialchars($name, ENT_QUOTES, 'UTF-8')
            . '" multiple size="' . min(10, max(4, count($options)))
            . '" class="form-control">';
        foreach ($options as $code => $label) {
            $html .= '<option value="'
                . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . '"'
                . (in_array($code, $selected, true) ? ' selected' : '')
                . '>' . htmlspecialchars($label . ' (' . $code . ')',
                    ENT_QUOTES, 'UTF-8') . '</option>';
        }
        $html .= '</select>';
        // Marker so "nothing selected" still posts and clears the
        // list (core strips ', --none--' from the saved value).
        $html .= '<input type="hidden" name="'
            . htmlspecialchars($name, ENT_QUOTES, 'UTF-8')
            . '" value="--none--">';
        $html .= '<div class="help-block">Pick every service to offer '
            . '(Ctrl/Cmd-click for several). None selected = module '
            . 'default services; a method/region carrier configuration '
            . 'can narrow this list.</div>';
        return $html;
    }
}

if (!function_exists('zen_cfg_zenx_elite_pickup')) {
    /**
     * Single dropdown for Direct <Carrier> Pickup Type /
     * Destination Entry. Blank = carrier/module default.
     * set_function form: zen_cfg_zenx_elite_pickup('ups',
     */
    function zen_cfg_zenx_elite_pickup($carrier, $value, $key = '')
    {
        $options = [
            'ups' => [
                '' => '-- carrier default --',
                'daily_pickup' => 'Daily Pickup',
                'customer_counter' => 'Customer Counter',
                'one_time_pickup' => 'One Time Pickup',
                'on_call_air' => 'On Call Air',
                'letter_center' => 'Letter Center',
                'air_service_center' => 'Air Service Center',
            ],
            'fedex' => [
                '' => '-- carrier default (drop off at FedEx location) --',
                'DROPOFF_AT_FEDEX_LOCATION' => 'Drop off at FedEx location',
                'CONTACT_FEDEX_TO_SCHEDULE' => 'Contact FedEx to schedule',
                'USE_SCHEDULED_PICKUP' => 'Use scheduled pickup',
            ],
            'usps' => [
                '' => '-- carrier default --',
                'DESTINATION_NETWORK_DISTRIBUTION_CENTER'
                    => 'Destination Network Distribution Center',
                'DESTINATION_SECTIONAL_CENTER_FACILITY'
                    => 'Destination Sectional Center Facility',
                'DESTINATION_DELIVERY_UNIT' => 'Destination Delivery Unit',
            ],
        ];
        $list = $options[strtolower((string)$carrier)] ?? ['' => '-- default --'];
        $current = trim((string)$value);
        // USPS values were stored upper-case; older rows may differ.
        if (!isset($list[$current])) {
            foreach (array_keys($list) as $code) {
                if (strcasecmp($code, $current) === 0) {
                    $current = $code;
                    break;
                }
            }
        }
        if (!isset($list[$current])) {
            $list[$current] = $current;
        }
        $html = '<select name="configuration['
            . htmlspecialchars((string)$key, ENT_QUOTES, 'UTF-8')
            . ']" class="form-control">';
        foreach ($list as $code => $label) {
            $html .= '<option value="'
                . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . '"'
                . ($code === $current ? ' selected' : '')
                . '>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
                . '</option>';
        }
        return $html . '</select>';
    }
}

if (!function_exists('zen_cfg_zenx_elite_residential')) {
    /**
     * Dropdown for Direct <Carrier> Residential Default.
     * Stored tokens stay inherit/yes/no; legacy True/False rows
     * show as yes/no and save back in the current form.
     * set_function form: zen_cfg_zenx_elite_residential(
     */
    function zen_cfg_zenx_elite_residential($value, $key = '')
    {
        $current = strtolower(trim((string)$value));
        if (in_array($current, ['1', 'true', 'yes'], true)) {
            $current = 'yes';
        } elseif (in_array($current, ['0', 'false', 'no'], true)) {
            $current = 'no';
        } else {
            $current = 'inherit';
        }
        $options = [
            'inherit' => 'As entered by the customer',
            'yes' => 'Always residential',
            'no' => 'Always commercial',
        ];
        $html = '<select name="configuration['
            . htmlspecialchars((string)$key, ENT_QUOTES, 'UTF-8')
            . ']" class="form-control">';
        foreach ($options as $code => $label) {
            $html .= '<option value="' . $code . '"'
                . ($code === $current ? ' selected' : '')
                . '>' . $label . '</option>';
        }
        return $html . '</select>';
    }
}

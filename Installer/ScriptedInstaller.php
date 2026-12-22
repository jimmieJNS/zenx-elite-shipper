<?php
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX Elite Shipper installer — v1.1.0 (method/region model).
 *
 * Elite is a SEPARATE module from zenX Shipping, with its own
 * identity throughout: plugin ZenxEliteShipper, shipping module
 * code zenxeliteshipper, MODULE_SHIPPING_ZENXELITESHIPPER_*
 * settings, zenx_elite_shipping_* tables and its own language
 * defines. It installs alongside zenX Shipping; nothing here
 * modifies, drops or renames zenX Shipping tables, settings,
 * triggers, registration or files. The only contact is an
 * optional read-only conversion copy (below).
 *
 * Registers the Modules > zenX Elite Shipper (Method
 * Management) and Modules > zenX Elite Shipper > Box Manager tab pages,
 * creates the
 * mirror tables (methods, regions, carrier_configs,
 * method_selections, postcode_geo, method_usage, boxes and the
 * hashed address_classifications cache) using the
 * store's DB_PREFIX, and adds the configured custom product
 * field / individual-rate columns when missing. The shipping
 * module itself is installed from Modules > Shipping like any
 * other shipping module, and ships disabled with blank carrier
 * credentials. Fresh installs create only Elite tables/settings.
 *
 * Conversion copy: when Elite has no methods yet and zenX
 * Shipping tables exist, methods/regions/selections/carrier
 * configs/postcode geolocation are copied into the Elite tables
 * (shipping-tag links become custom-field selections, custom
 * field "Shipping", value = former tag). Source data is only
 * read; no credential values are copied.
 *
 * Uninstall deregisters the Elite admin page and removes Elite
 * module configuration (credentials included). Elite tables and
 * product columns/data are retained; README/INSTRUCTIONS give
 * purge SQL. zenX Shipping is untouched by uninstall too.
 *
 * @license GNU General Public License v2.0
 */
class ScriptedInstaller extends ScriptedInstallBase
{
    /** zenX-owned table suffixes (without DB_PREFIX). */
    private function zenxTableSuffixes(): array
    {
        return ['methods', 'regions', 'carrier_configs',
            'method_selections', 'postcode_geo', 'method_usage', 'boxes',
            'address_classifications'];
    }

    private function dbPrefix(): string
    {
        return defined('DB_PREFIX') ? (string)DB_PREFIX : '';
    }

    private function tableExists(string $table): bool
    {
        global $db;
        $row = $db->Execute(
            "SELECT TABLE_NAME FROM information_schema.TABLES" .
            " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" .
            $db->prepare_input($table) . "' LIMIT 1"
        );
        return !$row->EOF;
    }

    /**
     * Adopt tables created by pre-DB_PREFIX versions on a prefixed
     * store: rename zenx_elite_shipping_* to PREFIX_zenx_elite_shipping_* when
     * only the unprefixed table exists. If both exist, nothing is
     * moved or deleted (the prefixed table is the live one).
     */
    private function adoptUnprefixedTables(): void
    {
        global $db;
        $prefix = $this->dbPrefix();
        if ($prefix === '') {
            return;
        }
        foreach ($this->zenxTableSuffixes() as $suffix) {
            $legacy = 'zenx_elite_shipping_' . $suffix;
            $prefixed = $prefix . $legacy;
            if (!$this->tableExists($prefixed) && $this->tableExists($legacy)) {
                $db->Execute("RENAME TABLE `" . $legacy . "` TO `" . $prefixed . "`");
            }
        }
    }



    private function registerAdminPage(): void
    {
        global $db;
        if (function_exists('zen_deregister_admin_pages')
            && function_exists('zen_register_admin_page')) {
            zen_deregister_admin_pages(['toolsZenxEliteShipper',
                'modulesZenxEliteShipper',
                'modulesZenxEliteShipperBoxes']);
            zen_register_admin_page('modulesZenxEliteShipper',
                'BOX_MODULES_ZENX_ELITE_SHIPPER',
                'FILENAME_ZENX_ELITE_SHIPPER', '', 'modules', 'Y', 26);
            // Box Manager lives on its tab inside Elite Shipper;
            // registered (for access control) but hidden from the
            // Modules menu so there is no second menu entry.
            zen_register_admin_page('modulesZenxEliteShipperBoxes',
                'BOX_MODULES_ZENX_ELITE_SHIPPER_BOXES',
                'FILENAME_ZENX_ELITE_SHIPPER', 'screen=boxes',
                'modules', 'N', 27);
        } else {
            $pagesTable = defined('TABLE_ADMIN_PAGES')
                ? TABLE_ADMIN_PAGES : $this->dbPrefix() . 'admin_pages';
            if ($this->tableExists($pagesTable)) {
                $db->Execute("DELETE FROM " . $pagesTable
                    . " WHERE page_key IN ('toolsZenxEliteShipper',"
                    . " 'modulesZenxEliteShipper',"
                    . " 'modulesZenxEliteShipperBoxes')");
                $db->Execute("INSERT INTO " . $pagesTable
                    . " (page_key, language_key, main_page, page_params,"
                    . " menu_key, display_on_menu, sort_order) VALUES"
                    . " ('modulesZenxEliteShipper',"
                    . " 'BOX_MODULES_ZENX_ELITE_SHIPPER',"
                    . " 'FILENAME_ZENX_ELITE_SHIPPER', '', 'modules', 'Y', 26),"
                    . " ('modulesZenxEliteShipperBoxes',"
                    . " 'BOX_MODULES_ZENX_ELITE_SHIPPER_BOXES',"
                    . " 'FILENAME_ZENX_ELITE_SHIPPER', 'screen=boxes',"
                    . " 'modules', 'N', 27)");
            }
        }
        $profilesTable = defined('TABLE_ADMIN_PAGES_TO_PROFILES')
            ? TABLE_ADMIN_PAGES_TO_PROFILES
            : $this->dbPrefix() . 'admin_pages_to_profiles';
        $db->Execute("INSERT IGNORE INTO " . $profilesTable .
            " (profile_id, page_key) VALUES"
            . " (1, 'modulesZenxEliteShipper'),"
            . " (1, 'modulesZenxEliteShipperBoxes')");
    }

    private function moduleInstance(): zenxeliteshipper
    {
        $moduleFile = dirname(__DIR__) . '/catalog/includes/modules/shipping/zenxeliteshipper.php';
        if (!class_exists('zenxeliteshipper')) {
            if (!is_file($moduleFile)) {
                throw new RuntimeException('zenX Elite Shipper module file not found: ' . $moduleFile);
            }
            require_once $moduleFile;
        }
        return new zenxeliteshipper();
    }

    private function ensureSchema(): void
    {
        $this->adoptUnprefixedTables();
        $module = $this->moduleInstance();
        $module->createZenxTables();
        $module->ensureShippingColumns();
    }

    /**
     * Add any module settings this version introduces that an
     * already-installed module does not have yet. zenxeliteshipper::install() inserts only missing keys
     * with their defaults and never overwrites an existing value,
     * so merchant settings (credentials included) survive. Runs
     * only when the module is actually installed; a store that has
     * not installed it yet gets every setting from Modules >
     * Shipping as usual.
     */
    private function ensureModuleSettings(): void
    {
        global $db;
        $configTable = defined('TABLE_CONFIGURATION')
            ? TABLE_CONFIGURATION
            : $this->dbPrefix() . 'configuration';
        $installed = $db->Execute(
            "SELECT configuration_value FROM " . $configTable .
            " WHERE configuration_key = 'MODULE_SHIPPING_INSTALLED' LIMIT 1"
        );
        if ($installed->EOF) {
            return;
        }
        $list = array_filter(array_map('trim',
            explode(';', (string)$installed->fields['configuration_value'])));
        if (!in_array('zenxeliteshipper.php', $list, true)) {
            return;
        }
        $this->moduleInstance()->install();
    }


    /* ---------------- zenX Elite Shipper migration ---------------- */

    /**
     * Settings introduced by zenX Elite Shipper. The shipping module's
     * own install() is the primary owner of module settings (see
     * ensureModuleSettings()); this list only guarantees the Elite
     * keys exist after a plugin install/upgrade even when the module
     * was already installed by an earlier zenX Shipping release whose
     * install() does not know them yet. Missing keys are inserted
     * with safe defaults; existing values are never overwritten.
     * Direct-carrier credential settings ship blank and are never
     * populated from any legacy table: the merchant re-enters direct
     * credentials in Modules > Shipping > zenX Elite Shipper.
     *
     * key suffix => [title, default, description, set_function]
     */
    public static function eliteSettingDefs(): array
    {
        $trueFalse = "zen_cfg_select_option(array('True', 'False'), ";
        return [
            'RATE_SOURCE' => ['Rate Source', 'direct',
                'Where live rates come from, parcel and freight alike: direct = parcel with your own UPS/FedEx/USPS credentials below and freight with the Direct Freightquote settings below; shipstation = parcel and freight through ShipStation v2 with the ShipStation API key below (carriers and freight provider connected in ShipStation). Methods, regions, rate tables, services and method source city/state/postcode are the same either way. An optional Freight Calculator Class overrides freight for both sources.',
                "zen_cfg_select_option(array('direct', 'shipstation'), "],
            'RESIDENTIAL_COMMERCIAL_MODE' => ['Residential/Commercial Auto Detection', 'company',
                'company (default) = company name filled in rates commercial, blank residential. company_address (recommended) = commercial only when a company name is entered AND the street address classifies commercial through ShipStation/Google/UPS/FedEx/USPS address validation (cached by hashed address; unknown rates residential), so a made-up company at a house cannot win commercial rates. address = classification alone. off = always residential. No street address (estimator) rates residential with no classification call. Per-carrier Residential yes/no still overrides; inherit = auto. Freight picker/region location still wins; otherwise an informed auto decision defaults freight to Residence or Commercial - No Dock.',
                "zen_cfg_select_option(array('company', 'company_address', 'address', 'off'), "],
            'SHIPSTATION_API_KEY' => ['ShipStation API Key', '',
                'ShipStation v2 API key (ShipStation > Settings > Account > API Settings > API Version V2), used only when Rate Source is shipstation. Enter it here yourself; it is never copied from legacy configuration. Keep it private.', ''],
            'HONOUR_FREE_SHIPPING_FLAGS' => ['Honour Always/Never Free Shipping Product Flags', 'True',
                'True = the Always Free Shipping / Never Free Shipping checkboxes on the product edit page are honoured: an always-free product ships at $0 on a free-shipping method whatever the cart total or its method assignment, and a never-free product is never covered by a $0 free-shipping rate (pickup/local $0 methods still apply). False = flags ignored.',
                $trueFalse],
            'CLEAN_FREIGHT_TITLES' => ['Clean Freight Titles', 'True',
                'True = freight carrier rows read clean like zenX Shipping: "Freight — Tforce Freight Standard | 1 Pallet 48x40x36 | ETA: arrive by Dec 24 (incl. 2-day processing)". False = freight rows use the method title template.',
                $trueFalse],
            'MIXED_CART_COMBINATIONS' => ['Mixed Cart Combinations', 'curated',
                'curated (default) = multi-shipment carts show a short list: cheapest combination per pickup/shipped pattern, plus fastest all-shipped when sooner, each option naming every shipment and where it ships from. all = every viable combination (full cross product). Single-shipment carts always show every service.',
                "zen_cfg_select_option(array('curated', 'all'), "],
            'SHOW_ETA' => ['Show ETA (Arrive By) in Rate Title', 'True',
                'True = carrier/freight rate titles show an estimated arrive-by date when the carrier returns a transit estimate, replacing the Ready by date so only one date shows. No transit estimate = no arrival date, never guessed.',
                $trueFalse],
            'USE_BOX_MANAGER' => ['Use Box Manager', 'True',
                'True = loose items are packed into the smallest active box defined in Modules > zenX Elite Shipper > Box Manager tab that the actual contents units pack into (stacked items pack-tested); own-box products ship alone. False / no box fits = stacked bounding box for multi-unit contents.',
                $trueFalse],
            'USPS_PRIORITY_PACKAGING' => ['USPS Priority Mail Packaging', 'your_package',
                'Choose how USPS Priority Mail is packaged. your_package (default) = Priority in your own package only, quoted by weight/dimensions and showing package size and pounds, no flat-rate sorting. flat_rate_fit = sort through every USPS Priority flat-rate envelope and box (smallest first, actual contents pack-tested, the smallest single container that holds everything always wins, and only when no single container fits do contents split across the fewest, then cheapest, containers (mixed containers allowed)); when the contents fit, the flat-rate Priority rate naming the chosen container (e.g. \"USPS Priority Mail - Medium Flat Rate Box (top-loading)\", no package size or weight) is shown and your package does not activate - your package activates only when nothing fits, dimensions are unknown, or the package is own-box/over 70 lb. cheapest = quote both ways internally and show only the cheaper Priority rate (your package wins ties). both = show both Priority rates (your package with size/pounds, and flat-rate container-named) and let the customer choose. With Ground Advantage, your_package/flat_rate_fit/cheapest show two USPS rows; both shows three. Other USPS services are not affected.',
                "zen_cfg_select_option(array('your_package', 'flat_rate_fit', 'cheapest', 'both'), "],
            'USPS_PRIORITY_ENVELOPE_FLEX_INCHES' => ['USPS Priority Envelope Flex Allowance (in)', '0.5',
                'Edited in Modules > zenX Elite Shipper > Box Manager tab (Padding / Flex Allowance), not on the module settings page. Extra thickness (inches) flat-rate envelopes are allowed to bulge when Priority contents are fit-tested: added to the envelope thickness only, footprint unchanged, and the container is still rated at its true size. 0.5 lets a 3 in thick item use the Padded Flat Rate Envelope (2.5 in practical thickness + 0.5 flex). Set 0 for strict inside dimensions. The envelope must still close within its normal folds - this is your packing judgement, not a USPS guarantee.', ''],
            'USPS_PRIORITY_BOX_FLEX_INCHES' => ['USPS Priority Box Flex Allowance (in)', '0.25',
                'Edited in Modules > zenX Elite Shipper > Box Manager tab (Padding / Flex Allowance), not on the module settings page. Extra thickness (inches) flat-rate boxes are allowed to flex when Priority contents are fit-tested: added to the box thickness only (lid bulge), footprint unchanged, and the container is still rated at its true size. Set 0 for strict inside dimensions. The box must still close within its normal folds - this is your packing judgement, not a USPS guarantee.', ''],
            'SHIPSTATION_CARRIER_IDS' => ['ShipStation Carrier IDs (optional)', '',
                'Optional comma-separated ShipStation carrier account IDs to rate with. Blank = auto-discover the UPS/FedEx/USPS accounts connected in ShipStation.', ''],
            'SHIPSTATION_FREIGHT_PROVIDER_ACCOUNT_ID' => ['ShipStation Freight Provider Account ID (optional)', '',
                'Freight provider account in ShipStation used for freight flags when Rate Source is shipstation. Blank = auto-discover the first connected freight provider.', ''],
            'SHIPSTATION_FREIGHT_DELIVERY_LOCATION' => ['ShipStation Freight Delivery Location', 'Residence',
                'Default ShipStation freight delivery location; a region calculator can override it.',
                "zen_cfg_select_option(array('Residence', 'Commercial - No Dock', 'Commercial - With Dock', 'Construction Site', 'Terminal Pickup'), "],
            'SHIPSTATION_FREIGHT_LIFTGATE' => ['ShipStation Freight Liftgate Delivery', 'True',
                'Quote ShipStation freight with liftgate delivery by default (never for Commercial - With Dock or Terminal Pickup).', $trueFalse],
            'SHIPSTATION_FREIGHT_NOTIFY' => ['ShipStation Freight Notify Before Delivery', 'True',
                'Quote ShipStation freight with notify-before-delivery.', $trueFalse],
            'SHIPSTATION_FREIGHT_DEFAULT_CLASS' => ['ShipStation Freight Default Class', '55',
                'Fallback freight class for ShipStation freight when neither the region nor the product provides one.', ''],
            'SHIPSTATION_FREIGHT_PALLET_TARE_LBS' => ['ShipStation Freight Pallet Tare (lb)', '40',
                'Pallet weight added per pallet before ShipStation freight rating.', ''],
            'SHIPSTATION_FREIGHT_PRICE_MODIFIER' => ['ShipStation Freight Price Modifier', '1',
                'Multiplier applied to ShipStation freight carrier rates. 1 = straight carrier rates.', ''],
            'SHIPSTATION_FREIGHT_HANDLING_FEE' => ['ShipStation Freight Handling Fee', '0',
                'Flat amount added to each ShipStation freight rate.', ''],
            'SHIPSTATION_FREIGHT_RATE_TYPE' => ['ShipStation Freight Rate Type', 'cheapest',
                'cheapest = only the lowest ShipStation freight carrier; all = every returned carrier. Region carrier SCACs limit the carriers offered.',
                "zen_cfg_select_option(array('cheapest', 'all'), "],
            'SHIPSTATION_FREIGHT_ZIP_CITY_LOOKUP' => ['ShipStation Freight ZIP City Lookup', 'True',
                'True = when the estimator is used ZIP-only, resolve the destination city/state from the ZIP for freight rating. A typed city/state is never overridden.', $trueFalse],
            'DIRECT_UPS_MODE' => ['Direct UPS Mode', 'sandbox',
                'sandbox = UPS test environment; production = live UPS rates.',
                "zen_cfg_select_option(array('sandbox', 'production'), "],
            'DIRECT_UPS_CLIENT_ID' => ['Direct UPS Client ID', '',
                'OAuth client ID from your UPS developer app. Enter it here yourself; it is never copied from legacy configuration. Keep it private.', ''],
            'DIRECT_UPS_CLIENT_SECRET' => ['Direct UPS Client Secret', '',
                'OAuth client secret from your UPS developer app. Enter it here yourself; it is never copied from legacy configuration. Keep it private.', ''],
            'DIRECT_UPS_ACCOUNT' => ['Direct UPS Account Number', '',
                'Your UPS shipper account number, used for account/negotiated rates when enabled below.', ''],
            'DIRECT_UPS_SERVICES' => ['Direct UPS Services', '',
                'Pick the UPS services to offer from the dropdown (Ctrl/Cmd-click for several). None selected = module default services; a method/region carrier configuration can narrow this list.',
                "zen_cfg_zenx_elite_services('ups', "],
            'DIRECT_UPS_PICKUP' => ['Direct UPS Pickup Type', '',
                'How UPS collects parcels, sent with direct rate requests.',
                "zen_cfg_zenx_elite_pickup('ups', "],
            'DIRECT_UPS_RESIDENTIAL' => ['Direct UPS Residential Default', 'inherit',
                'As entered by the customer, or force residential/commercial rating unless a method/region carrier configuration says otherwise.',
                'zen_cfg_zenx_elite_residential('],
            'DIRECT_UPS_NEGOTIATED' => ['Direct UPS Negotiated Rates', 'True',
                'True = request your account/negotiated UPS rates in direct rating (requires the account number above).',
                $trueFalse],
            'DIRECT_UPS_DECLARED_VALUE' => ['Direct UPS Declared Value', '',
                'Blank = none. A number = declared value per package; subtotal = package share of the shipment subtotal. The declared value is passed to the carrier; any carrier declared-value fee is included in the carrier rate. This is not a zenX insurance charge.',
                ''],
            'DIRECT_UPS_SIGNATURE' => ['Direct UPS Signature', 'inherit',
                'Delivery confirmation/signature included in direct rates: inherit/none, delivery, signature or adult_signature.',
                "zen_cfg_select_option(array('inherit', 'none', 'delivery', 'signature', 'adult_signature'), "],
            'DIRECT_FEDEX_MODE' => ['Direct FedEx Mode', 'sandbox',
                'sandbox = FedEx test environment; production = live FedEx rates.',
                "zen_cfg_select_option(array('sandbox', 'production'), "],
            'DIRECT_FEDEX_CLIENT_ID' => ['Direct FedEx Client ID (API Key)', '',
                'OAuth client ID / API key from your FedEx developer project. Enter it here yourself; it is never copied from legacy configuration. Keep it private.', ''],
            'DIRECT_FEDEX_CLIENT_SECRET' => ['Direct FedEx Client Secret', '',
                'OAuth client secret from your FedEx developer project. Enter it here yourself; it is never copied from legacy configuration. Keep it private.', ''],
            'DIRECT_FEDEX_ACCOUNT' => ['Direct FedEx Account Number', '',
                'Your FedEx shipping account number, sent with direct rate requests.', ''],
            'DIRECT_FEDEX_SERVICES' => ['Direct FedEx Services', '',
                'Pick the FedEx services to offer from the dropdown (Ctrl/Cmd-click for several). None selected = module default services; a method/region carrier configuration can narrow this list.',
                "zen_cfg_zenx_elite_services('fedex', "],
            'DIRECT_FEDEX_PICKUP' => ['Direct FedEx Pickup Type', '',
                'How FedEx receives parcels, sent with direct rate requests.',
                "zen_cfg_zenx_elite_pickup('fedex', "],
            'DIRECT_FEDEX_RESIDENTIAL' => ['Direct FedEx Residential Default', 'inherit',
                'As entered by the customer, or force residential/commercial rating unless a method/region carrier configuration says otherwise.',
                'zen_cfg_zenx_elite_residential('],
            'DIRECT_FEDEX_NEGOTIATED' => ['Direct FedEx Account Rates', 'True',
                'True = request your account rates in direct FedEx rating (requires the account number above).',
                $trueFalse],
            'DIRECT_FEDEX_DECLARED_VALUE' => ['Direct FedEx Declared Value', '',
                'Blank = none. A number = declared value per package; subtotal = package share of the shipment subtotal. The declared value is passed to the carrier; any carrier declared-value fee is included in the carrier rate. This is not a zenX insurance charge.',
                ''],
            'DIRECT_FEDEX_SIGNATURE' => ['Direct FedEx Signature', 'inherit',
                'Delivery confirmation/signature included in direct rates: inherit/none, delivery, signature or adult_signature.',
                "zen_cfg_select_option(array('inherit', 'none', 'delivery', 'signature', 'adult_signature'), "],
            'DIRECT_USPS_MODE' => ['Direct USPS Mode', 'sandbox',
                'sandbox = USPS test environment; production = live USPS prices.',
                "zen_cfg_select_option(array('sandbox', 'production'), "],
            'DIRECT_USPS_CLIENT_ID' => ['Direct USPS Client ID', '',
                'OAuth client ID from your USPS developer app. Enter it here yourself; it is never copied from legacy configuration. Keep it private.', ''],
            'DIRECT_USPS_CLIENT_SECRET' => ['Direct USPS Client Secret', '',
                'OAuth client secret from your USPS developer app. Enter it here yourself; it is never copied from legacy configuration. Keep it private.', ''],
            'DIRECT_USPS_ACCOUNT' => ['Direct USPS Account Number', '',
                'Optional USPS account number matching the account type above. Enter it here yourself; it is never copied from legacy configuration.', ''],
            'DIRECT_USPS_SERVICES' => ['Direct USPS Services', '',
                'Pick the USPS services to offer from the dropdown (Ctrl/Cmd-click for several). None selected = module default services; a method/region carrier configuration can narrow this list.',
                "zen_cfg_zenx_elite_services('usps', "],
            'DIRECT_USPS_NEGOTIATED' => ['Direct USPS Account Pricing', 'False',
                'True = request USPS account pricing (requires the account number above).',
                $trueFalse],
            'DIRECT_USPS_PICKUP' => ['Direct USPS Destination Entry', '',
                'Optional USPS destination-entry facility type for direct price requests.',
                "zen_cfg_zenx_elite_pickup('usps', "],
            'DIRECT_USPS_RESIDENTIAL' => ['Direct USPS Residential Default', 'inherit',
                'As entered by the customer, or force residential/commercial rating unless a method/region carrier configuration says otherwise.',
                'zen_cfg_zenx_elite_residential('],
            'DIRECT_USPS_DECLARED_VALUE' => ['Direct USPS Declared Value', '',
                'Blank = none. A number = declared value per package; subtotal = package share of the shipment subtotal. The declared value is passed to USPS where the service supports it; any USPS fee is included in the USPS price. This is not a zenX insurance charge.',
                ''],
            'DIRECT_USPS_SIGNATURE' => ['Direct USPS Signature', 'inherit',
                'Delivery confirmation/signature included in direct rates: inherit/none, delivery, signature or adult_signature.',
                "zen_cfg_select_option(array('inherit', 'none', 'delivery', 'signature', 'adult_signature'), "],
            'CUSTOM_FIELD_NAME' => ['Custom Product Field Name', '',
                'Name of the products-table column whose per-product value assigns products to methods (method product selection by custom-field value). Blank = custom-field selection off. The column must exist on the products table; values are read at quote time, so bulk imports take effect immediately.', ''],
            'CUSTOM_FIELD_LABEL' => ['Custom Product Field Label', '',
                'Admin label shown for the custom product field. Blank = use the column name.', ''],
            'CUSTOM_FIELD_VALUES' => ['Custom Product Field Values', '',
                'Optional predefined values as value=Title pairs, comma-separated (e.g. standard=Standard goods, bulky=Bulky goods). Lets you link a method to a value no product uses yet and shows friendly titles. Blank = values are discovered from products in use.', ''],
            'INDIVIDUAL_RATE_FIELDS' => ['Individual Rate Fields', '',
                'Products-table columns usable as products_table_value[column] in rate tables, as column=Title pairs, comma-separated (a plain column name also works). Example: ship_rate_us=US rate, ship_rate_ca=Canada rate. Each column should be a nullable numeric column on the products table.', ''],
            'SERVER_TIME_COMPENSATION_HOURS' => ['Server Time Compensation (hours)', '0',
                'Hour offset added to server time before method availability/shipping schedules are evaluated, so schedules run in store time when the server clock differs. 0 = server time is store time. No effect when scheduling is unused.', ''],
            'DEBUG_OUTPUT' => ['Debug Output', 'off',
                'off = no quoting explanation. on / extended = show why each method/region matched or not, which rate band applied, package splits, surcharges and filtered carrier services on the shipping estimator and shipping step only (never on payment/confirmation, and never with credentials). Turn off on a live store; debug output before redirects can create myDebug log files.',
                "zen_cfg_select_option(array('off', 'on', 'extended'), "],
            'DIRECT_FREIGHTQUOTE_MODE' => ['Direct Freightquote Mode', 'sandbox',
                'sandbox = Freightquote/Navisphere test environment; production = live Freightquote LTL rates.',
                "zen_cfg_select_option(array('sandbox', 'production'), "],
            'DIRECT_FREIGHTQUOTE_CLIENT_ID' => ['Direct Freightquote Client ID', '',
                'Navisphere API client ID for the bundled Freightquote calculator. Enter it here yourself; keep it private.', ''],
            'DIRECT_FREIGHTQUOTE_CLIENT_SECRET' => ['Direct Freightquote Client Secret', '',
                'Navisphere API client secret for the bundled Freightquote calculator. Enter it here yourself; keep it private.', ''],
            'DIRECT_FREIGHTQUOTE_CUSTOMER_CODE' => ['Direct Freightquote Customer Code', '',
                'Navisphere customer code for the bundled Freightquote calculator.', ''],
            'DIRECT_FREIGHTQUOTE_DELIVERY_LOCATION' => ['Direct Freightquote Delivery Location', 'Residence',
                'Default freight delivery location. A method/region Freightquote calculator can override it.',
                "zen_cfg_select_option(array('Residence', 'Commercial - No Dock', 'Commercial - With Dock', 'Construction Site', 'Terminal Pickup'), "],
            'DIRECT_FREIGHTQUOTE_LIFTGATE' => ['Direct Freightquote Liftgate Delivery', 'False',
                'Quote Freightquote LTL with liftgate delivery by default.',
                $trueFalse],
            'DIRECT_FREIGHTQUOTE_DEFAULT_CLASS' => ['Direct Freightquote Default Class', '70',
                'Fallback freight class when neither the region nor the product provides one.', ''],
            'DIRECT_FREIGHTQUOTE_PALLET_TARE_LBS' => ['Direct Freightquote Pallet Tare (lb)', '40',
                'Pallet weight added per pallet before Freightquote rating.', ''],
            'DIRECT_FREIGHTQUOTE_PRICE_MODIFIER' => ['Direct Freightquote Price Modifier', '1',
                'Multiplier applied to Freightquote carrier rates. 1 = straight carrier rates.', ''],
            'DIRECT_FREIGHTQUOTE_HANDLING_FEE' => ['Direct Freightquote Handling Fee', '0',
                'Flat amount added to each Freightquote rate.', ''],
            'DIRECT_FREIGHTQUOTE_RATE_TYPE' => ['Direct Freightquote Rate Type', 'cheapest',
                'cheapest = offer only the lowest Freightquote carrier; all = offer every returned carrier. Carrier SCACs entered on a region calculator always limit the carriers offered.',
                "zen_cfg_select_option(array('cheapest', 'all'), "],
            'FREIGHT_CALCULATOR_CLASS' => ['Freight Calculator Class (optional override)', '',
                'Optional PHP class name overriding freight rating for both rate sources (static quote(array $context): array). Blank = direct Freightquote or ShipStation freight, following Rate Source.', ''],
            'METHOD_TITLE_TEMPLATE' => ['Method Title Template', '',
                'Optional layout template for a single method title. Blank = language-file default. Placement tags: {method_total}, {rate_calc_desc}, {surcharge_info}, {region_title}, {package_weights_desc}, {method_extra_title}.', ''],
            'COMBINATION_TITLE_TEMPLATE' => ['Combination Title Template', '',
                'Optional layout template when several methods combine to cover one cart. Blank = language-file default.', ''],
        ];
    }

    private function configTable(): string
    {
        return defined('TABLE_CONFIGURATION')
            ? TABLE_CONFIGURATION
            : $this->dbPrefix() . 'configuration';
    }

    private function zenxTableName(string $suffix): string
    {
        return $this->dbPrefix() . 'zenx_elite_shipping_' . $suffix;
    }

    /** @return string[] column names of $table (empty when absent) */
    private function columnsOf(string $table): array
    {
        global $db;
        $columns = [];
        $rows = $db->Execute(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS" .
            " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" .
            $db->prepare_input($table) . "'"
        );
        while (!$rows->EOF) {
            $columns[] = (string)$rows->fields['COLUMN_NAME'];
            $rows->MoveNext();
        }
        return $columns;
    }

    private function addColumnIfMissing(string $table, string $column, string $definition): void
    {
        global $db;
        if (!$this->tableExists($table)) {
            return;
        }
        if (!in_array($column, $this->columnsOf($table), true)) {
            $shown = $db->Execute("SHOW COLUMNS FROM `" . $table
                . "` LIKE '" . $column . "'");
            if ($shown->EOF) {
                $db->Execute("ALTER TABLE `" . $table . "` ADD COLUMN `" . $column . "` " . $definition);
            }
        }
    }

    /**
     * One-time processing-days migration: Processing Days is a
     * single per-method setting (pickup, flat and carrier rates
     * alike). Seed it from zenX Shipping carrier configs (same
     * method_refs from conversion) via Elite carrier configs,
     * taking the largest carrier value for the method when the
     * method is still 0, then sync carrier rows to the method
     * value so the old per-carrier copies cannot drift.
     */
    private function migrateProcessingDays(): void
    {
        global $db;
        try {
            $elite = $this->zenxTableName('carrier_configs');
            $methods = $this->zenxTableName('methods');
            if (!$this->tableExists($elite)
                || !$this->tableExists($methods)) {
                return;
            }
            $legacy = DB_PREFIX . 'zenx_shipping_carrier_configs';
            if ($this->tableExists($legacy)
                && in_array('processing_days',
                    $this->columnsOf($legacy), true)) {
                $db->Execute(
                    "UPDATE `" . $elite . "` e JOIN `" . $legacy
                    . "` z ON z.method_ref = e.method_ref"
                    . " AND LOWER(z.carrier) = LOWER(e.carrier)"
                    . " SET e.processing_days = z.processing_days"
                    . " WHERE e.processing_days = 0"
                    . " AND z.processing_days > 0");
            }
            $db->Execute(
                "UPDATE `" . $methods . "` m JOIN (SELECT method_ref,"
                . " MAX(processing_days) AS days FROM `" . $elite
                . "` GROUP BY method_ref) c"
                . " ON c.method_ref = m.method_ref"
                . " SET m.processing_days = c.days"
                . " WHERE m.processing_days = 0 AND c.days > 0");
            $db->Execute(
                "UPDATE `" . $elite . "` e JOIN `" . $methods
                . "` m ON m.method_ref = e.method_ref"
                . " SET e.processing_days = m.processing_days");
        } catch (Throwable $e) {
        }
    }

    /**
     * Additive Elite schema (idempotent). Internal table/column names
     * stay zenx_elite_shipping_* / zenxeliteshipper for compatibility with
     * existing merchant data; only the product name changed.
     */
    private function ensureEliteSchema(): void
    {
        global $db;
        $methods = $this->zenxTableName('methods');
        foreach ([
            'sort_order' => "int NOT NULL DEFAULT 0",
            'fallover' => "tinyint NOT NULL DEFAULT 0",
            'availability_mode' => "varchar(32) NOT NULL DEFAULT ''",
            'availability_start' => "datetime NULL DEFAULT NULL",
            'availability_end' => "datetime NULL DEFAULT NULL",
            'weekly_start_day' => "tinyint NULL DEFAULT NULL",
            'weekly_start_time' => "varchar(8) NOT NULL DEFAULT ''",
            'weekly_cutoff_day' => "tinyint NULL DEFAULT NULL",
            'weekly_cutoff_time' => "varchar(8) NOT NULL DEFAULT ''",
            'usage_limit' => "int NOT NULL DEFAULT 0",
            'shipping_mode' => "varchar(32) NOT NULL DEFAULT ''",
            'shipping_datetime' => "datetime NULL DEFAULT NULL",
            'weekly_shipping_day' => "tinyint NULL DEFAULT NULL",
            'weekly_shipping_time' => "varchar(8) NOT NULL DEFAULT ''",
            'weeks_to_show' => "int NOT NULL DEFAULT 1",
            'source_city' => "varchar(100) NOT NULL DEFAULT ''",
            'source_state' => "varchar(10) NOT NULL DEFAULT ''",
            'source_postcode' => "varchar(20) NOT NULL DEFAULT ''",
            'processing_days' => "int NOT NULL DEFAULT 0",
            'show_package_size' => "tinyint NOT NULL DEFAULT 1",
            'show_processing_days' => "tinyint NOT NULL DEFAULT 1",
        ] as $column => $definition) {
            $this->addColumnIfMissing($methods, $column, $definition);
        }
        $regions = $this->zenxTableName('regions');
        foreach ([
            'sort_order' => "int NOT NULL DEFAULT 0",
            'admin_title' => "varchar(191) NOT NULL DEFAULT ''",
            'definition_type' => "varchar(20) NOT NULL DEFAULT 'address'",
            'distance' => "decimal(10,2) NOT NULL DEFAULT 0",
            'distance_unit' => "varchar(10) NOT NULL DEFAULT 'mi'",
            'tax_class_id' => "int NOT NULL DEFAULT 0",
            'rates_include_tax' => "tinyint NOT NULL DEFAULT 0",
            'limit_inclusivity' => "varchar(20) NOT NULL DEFAULT ''",
            'price_includes_tax' => "tinyint NOT NULL DEFAULT 0",
            'max_package_weight' => "decimal(10,2) NOT NULL DEFAULT 0",
            'packaging_weights' => "text",
            'surcharge' => "text",
            'surcharge_title' => "varchar(191) NOT NULL DEFAULT ''",
            'source_country' => "varchar(10) NOT NULL DEFAULT ''",
            'source_city' => "varchar(100) NOT NULL DEFAULT ''",
            'source_state' => "varchar(10) NOT NULL DEFAULT ''",
            'source_postcode' => "varchar(20) NOT NULL DEFAULT ''",
        ] as $column => $definition) {
            $this->addColumnIfMissing($regions, $column, $definition);
        }
        $carriers = $this->zenxTableName('carrier_configs');
        foreach ([
            'region_ref' => "int NOT NULL DEFAULT 0",
            'config_json' => "text",
            'processing_days' => "int NOT NULL DEFAULT 0",
        ] as $column => $definition) {
            $this->addColumnIfMissing($carriers, $column, $definition);
        }
        $this->migrateProcessingDays();
        // Per-region carrier rows need (method, carrier, region)
        // uniqueness; older installs are unique on (method, carrier)
        // only, which would block a second region row for a carrier.
        if ($this->tableExists($carriers)) {
            $indexColumns = [];
            $rows = $db->Execute(
                "SELECT INDEX_NAME, COLUMN_NAME FROM information_schema.STATISTICS" .
                " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" .
                $db->prepare_input($carriers) . "' AND NON_UNIQUE = 0" .
                " AND INDEX_NAME <> 'PRIMARY' ORDER BY INDEX_NAME, SEQ_IN_INDEX"
            );
            while (!$rows->EOF) {
                $indexColumns[(string)$rows->fields['INDEX_NAME']][] =
                    (string)$rows->fields['COLUMN_NAME'];
                $rows->MoveNext();
            }
            $hasRegionUnique = false;
            foreach ($indexColumns as $indexName => $cols) {
                if ($cols === ['method_ref', 'carrier', 'region_ref']) {
                    $hasRegionUnique = true;
                } elseif ($cols === ['method_ref', 'carrier']
                    && preg_match('/^[A-Za-z0-9_]+$/', $indexName)) {
                    $still = $db->Execute("SHOW INDEX FROM `" . $carriers
                        . "` WHERE Key_name = '" . $indexName . "'");
                    if (!$still->EOF) {
                        $db->Execute("ALTER TABLE `" . $carriers
                            . "` DROP INDEX `" . $indexName . "`");
                    }
                }
            }
            if (!$hasRegionUnique) {
                // information_schema.STATISTICS can lag DDL run
                // earlier in this process; SHOW INDEX is current.
                $still = $db->Execute("SHOW INDEX FROM `" . $carriers
                    . "` WHERE Key_name = 'idx_method_carrier_region'");
                if ($still->EOF) {
                    $db->Execute("ALTER TABLE `" . $carriers . "`" .
                        " ADD UNIQUE KEY idx_method_carrier_region (method_ref, carrier, region_ref)");
                }
            }
        }
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $this->zenxTableName('boxes') . " (
            id int NOT NULL AUTO_INCREMENT, title varchar(100) NOT NULL DEFAULT '',
            length decimal(8,2) NOT NULL DEFAULT 0, width decimal(8,2) NOT NULL DEFAULT 0,
            height decimal(8,2) NOT NULL DEFAULT 0, weight decimal(8,2) NOT NULL DEFAULT 0,
            volume decimal(12,2) NOT NULL DEFAULT 0,
            box_type varchar(40) NOT NULL DEFAULT 'custom_box',
            status tinyint NOT NULL DEFAULT 1,
            PRIMARY KEY (id), KEY idx_volume (volume), KEY idx_status (status)
            ) DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $this->zenxTableName('method_selections') . " (
            id int NOT NULL AUTO_INCREMENT, method_ref int NOT NULL,
            selection_type varchar(20) NOT NULL,
            selection_id int NOT NULL DEFAULT 0,
            selection_value varchar(191) NOT NULL DEFAULT '',
            attributes_json text,
            PRIMARY KEY (id), KEY idx_method (method_ref),
            KEY idx_type_id (selection_type, selection_id)
            ) DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $this->zenxTableName('postcode_geo') . " (
            id int NOT NULL AUTO_INCREMENT, country varchar(10) NOT NULL DEFAULT '',
            postcode_prefix varchar(20) NOT NULL DEFAULT '',
            latitude decimal(10,6) NOT NULL DEFAULT 0,
            longitude decimal(10,6) NOT NULL DEFAULT 0,
            PRIMARY KEY (id), UNIQUE KEY idx_country_prefix (country, postcode_prefix)
            ) DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $this->zenxTableName('order_packages') . " (
            id int NOT NULL AUTO_INCREMENT, orders_id int NOT NULL DEFAULT 0,
            package_num int NOT NULL DEFAULT 1,
            box_name varchar(100) NOT NULL DEFAULT '',
            length decimal(8,2) NOT NULL DEFAULT 0, width decimal(8,2) NOT NULL DEFAULT 0,
            height decimal(8,2) NOT NULL DEFAULT 0, weight decimal(8,2) NOT NULL DEFAULT 0,
            own_box tinyint NOT NULL DEFAULT 0,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id), UNIQUE KEY idx_order_package (orders_id, package_num)
            ) DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $this->zenxTableName('method_usage') . " (
            id int NOT NULL AUTO_INCREMENT, method_ref int NOT NULL,
            period_key varchar(64) NOT NULL DEFAULT '',
            shipping_datetime datetime NULL DEFAULT NULL,
            orders_id int NOT NULL DEFAULT 0,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id), UNIQUE KEY idx_order_method (orders_id, method_ref),
            KEY idx_method_period (method_ref, period_key)
            ) DEFAULT CHARSET=utf8mb4");
    }

    /** Insert any missing Elite settings; never overwrite a value. */
    private function ensureEliteSettings(): void
    {
        global $db;
        $configTable = $this->configTable();
        $sort = 900;
        foreach (self::eliteSettingDefs() as $suffix => [$title, $default, $description, $setFunction]) {
            $key = 'MODULE_SHIPPING_ZENXELITESHIPPER_' . $suffix;
            $exists = $db->Execute(
                "SELECT configuration_id FROM " . $configTable .
                " WHERE configuration_key = '" . $db->prepare_input($key) . "' LIMIT 1"
            );
            if (!$exists->EOF) {
                // Refresh wording/dropdowns on upgrade; the
                // merchant's value is never touched.
                $db->Execute(
                    "UPDATE " . $configTable .
                    " SET configuration_description = '" .
                    $db->prepare_input($description) . "'," .
                    " set_function = '" .
                    $db->prepare_input((string)$setFunction) . "'" .
                    " WHERE configuration_key = '" .
                    $db->prepare_input($key) . "'"
                );
            }
            if ($exists->EOF) {
                $db->Execute(
                    "INSERT IGNORE INTO " . $configTable .
                    " (configuration_title, configuration_key, configuration_value," .
                    " configuration_description, configuration_group_id, sort_order," .
                    " use_function, set_function, date_added) VALUES (" .
                    "'" . $db->prepare_input($title) . "', " .
                    "'" . $db->prepare_input($key) . "', " .
                    "'" . $db->prepare_input($default) . "', " .
                    "'" . $db->prepare_input($description) . "', " .
                    "6, " . $sort . ", '', " .
                    "'" . $db->prepare_input((string)$setFunction) . "', now())"
                );
            }
            $sort++;
        }
    }


    /** Actual table name (prefixed or not), or null. */
    private function existingTable(string $base): ?string
    {
        $prefixed = $this->dbPrefix() . $base;
        if ($prefixed !== $base && $this->tableExists($prefixed)) {
            return $prefixed;
        }
        return $this->tableExists($base) ? $base : null;
    }

    /**
     * v1.2.14: the freight rate-table action is named freight
     * (freight is quoted through the store's freight provider,
     * not a legacy freight-service name). Rewrite
     * stored rate tables and carrier rows; the
     * evaluator still accepts the legacy action name on import.
     */
    private function migrateFreightActionName(): void
    {
        global $db;
        $prefix = $this->dbPrefix() . 'zenx_elite_shipping_';
        if ($this->tableExists($prefix . 'regions')) {
            $db->Execute("UPDATE " . $prefix . "regions"
                . " SET table_of_rates = REPLACE(table_of_rates,"
                . " ':freightquote', ':freight')"
                . " WHERE table_of_rates LIKE '%:freightquote%'");
        }
        foreach (['carrier_configs'] as $suffix) {
            if ($this->tableExists($prefix . $suffix)) {
                $db->Execute("UPDATE " . $prefix . $suffix
                    . " SET carrier = 'freight'"
                    . " WHERE carrier = 'freightquote'");
            }
        }
    }





    /**
     * Optional conversion copy from zenX Shipping (read-only on
     * the source): when Elite has no methods yet and zenX
     * Shipping tables exist, copy methods, regions, selections,
     * carrier configs and postcode geolocation into the Elite
     * tables, converting shipping-tag links to custom-field
     * selections (custom field "Shipping", value = former tag).
     * zenX Shipping data, settings and triggers are untouched,
     * and no credential values are copied. Runs once: a
     * non-empty Elite methods table is never overwritten.
     */
    private function copyConversionFromZenxShipping(): void
    {
        global $db;
        $prefix = $this->dbPrefix();
        $src = static fn($suffix) => $prefix . 'zenx_shipping_' . $suffix;
        $dst = fn($suffix) => $this->zenxTableName($suffix);
        if (!$this->tableExists($src('methods'))
            || !$this->tableExists($dst('methods'))) {
            return;
        }
        $count = $db->Execute("SELECT COUNT(*) AS c FROM " . $dst('methods'));
        if ($count->EOF || (int)$count->fields['c'] > 0) {
            return;
        }
        $copy = function (string $suffix, array $columns) use ($db, $src, $dst): void {
            if (!$this->tableExists($src($suffix))
                || !$this->tableExists($dst($suffix))) {
                return;
            }
            $srcCols = $this->columnsOf($src($suffix));
            $dstCols = $this->columnsOf($dst($suffix));
            $cols = array_values(array_intersect($columns, $srcCols, $dstCols));
            if ($cols === []) {
                return;
            }
            $list = implode(', ', $cols);
            $db->Execute("INSERT IGNORE INTO " . $dst($suffix)
                . " (" . $list . ") SELECT " . $list
                . " FROM " . $src($suffix));
        };
        $copy('methods', ['method_ref', 'admin_title', 'method_title',
            'enabled', 'sort_order', 'fallover', 'availability_mode',
            'availability_start', 'availability_end', 'weekly_start_day',
            'weekly_start_time', 'weekly_cutoff_day', 'weekly_cutoff_time',
            'usage_limit', 'shipping_mode', 'shipping_datetime',
            'weekly_shipping_day', 'weekly_shipping_time', 'weeks_to_show',
            'source_city', 'source_state', 'source_postcode']);
        $copy('regions', ['id', 'method_ref', 'region', 'region_title',
            'countries_postcodes', 'table_of_rates', 'sort_order',
            'admin_title', 'definition_type', 'distance', 'distance_unit',
            'tax_class_id', 'rates_include_tax', 'limit_inclusivity',
            'price_includes_tax', 'max_package_weight', 'packaging_weights',
            'surcharge', 'surcharge_title', 'source_country',
            'source_postcode']);
        $copy('method_selections', ['method_ref', 'selection_type',
            'selection_id', 'selection_value', 'attributes_json']);
        // source_address deliberately not copied: no source
        // street address is needed or used (column kept, blank).
        $copy('carrier_configs', ['method_ref', 'carrier', 'region_ref',
            'services', 'source_city', 'source_state',
            'source_postcode', 'config_json']);
        $copy('postcode_geo', ['country', 'postcode_prefix',
            'latitude', 'longitude']);
        // Tag links -> custom-field selections on the Elite side.
        if ($this->tableExists($src('tag_methods'))) {
            $productsTable = defined('TABLE_PRODUCTS')
                ? TABLE_PRODUCTS : $prefix . 'products';
            if (in_array('Shipping', $this->columnsOf($productsTable), true)) {
                $configTable = $this->configTable();
                $row = $db->Execute(
                    "SELECT configuration_value FROM " . $configTable
                    . " WHERE configuration_key = 'MODULE_SHIPPING_ZENXELITESHIPPER_CUSTOM_FIELD_NAME'"
                    . " LIMIT 1");
                if ($row->EOF
                    || trim((string)$row->fields['configuration_value']) === '') {
                    $db->Execute(
                        "INSERT INTO " . $configTable
                        . " (configuration_title, configuration_key,"
                        . " configuration_value, configuration_description,"
                        . " configuration_group_id, sort_order, use_function,"
                        . " set_function, date_added) VALUES"
                        . " ('Custom Product Field Name',"
                        . " 'MODULE_SHIPPING_ZENXELITESHIPPER_CUSTOM_FIELD_NAME',"
                        . " 'Shipping',"
                        . " 'Products-table column whose value assigns products to methods.',"
                        . " 6, 950, '', '', now())"
                        . " ON DUPLICATE KEY UPDATE configuration_value = 'Shipping'");
                }
                $rows = $db->Execute(
                    "SELECT tag, method_ref FROM " . $src('tag_methods')
                    . " WHERE TRIM(tag) <> ''");
                while (!$rows->EOF) {
                    $tag = trim((string)$rows->fields['tag']);
                    $ref = (int)$rows->fields['method_ref'];
                    if ($tag !== '' && $ref > 0) {
                        $exists = $db->Execute(
                            "SELECT id FROM " . $dst('method_selections')
                            . " WHERE method_ref = " . $ref
                            . " AND selection_type = 'custom_field'"
                            . " AND selection_value = '"
                            . $db->prepare_input($tag) . "' LIMIT 1");
                        if ($exists->EOF) {
                            $db->Execute(
                                "INSERT INTO " . $dst('method_selections')
                                . " (method_ref, selection_type, selection_id,"
                                . " selection_value, attributes_json) VALUES ("
                                . $ref . ", 'custom_field', 0, '"
                                . $db->prepare_input($tag) . "', '')");
                        }
                    }
                    $rows->MoveNext();
                }
            }
        }
    }

    /**
     * Move source city/state/postcode onto the method.
     *
     * Existing installs kept the ships-from city/state/ZIP on
     * carrier-config rows (and a postcode on regions), while the
     * store source settings held one global city/state/ZIP that
     * could not be cloned per method. For every method whose
     * source fields are still blank, pick the best existing
     * carrier-config source: a carrier actually named by the
     * method's rate tables first, then a complete city/state/ZIP
     * tuple, then a non-store ZIP (vendor drop-ship beats the
     * store fallback some USPS rows carried), then direct
     * carriers before freight. The chosen tuple is written to
     * the method and synced back to all of the method's carrier
     * configs and region postcodes, so admin, rating and any
     * legacy reader agree. Methods with no carrier source stay
     * blank methods receive the old module Store Source, which
     * is then deleted. Idempotent: a method that
     * already has a source postcode is never overwritten, only
     * re-synced to its carrier/region rows.
     */

    /**
     * Box Manager incorporation: copy existing boxes into Elite's
     * own boxes table once (only when Elite's table is empty, so
     * merchant edits in Elite are never overwritten). Source is
     * zenX Shipping's boxes table when present. Source table is
     * read only and left untouched.
     */
    private function migrateBoxes(): void
    {
        global $db;
        $target = $this->zenxTableName('boxes');
        if (!$this->tableExists($target)) {
            return;
        }
        $count = $db->Execute("SELECT COUNT(*) AS c FROM " . $target);
        if (!$count->EOF && (int)$count->fields['c'] > 0) {
            return;
        }
        $source = $this->existingTable('zenx_shipping_boxes');
        if ($source === null) {
            return;
        }
        $cols = $this->columnsOf($source);
        $pick = static function (string $col, string $default) use ($cols): string {
            return in_array($col, $cols, true) ? $col : $default . ' AS ' . $col;
        };
        $rows = $db->Execute(
            "SELECT " . implode(', ', [
                $pick('title', "''"), $pick('length', '0'),
                $pick('width', '0'), $pick('height', '0'),
                $pick('weight', '0'), $pick('volume', '0'),
                $pick('box_type', "'custom_box'"), $pick('status', '1'),
            ]) . " FROM " . $source);
        while (!$rows->EOF) {
            $f = $rows->fields;
            $length = (float)($f['length'] ?? 0);
            $width = (float)($f['width'] ?? 0);
            $height = (float)($f['height'] ?? 0);
            $volume = (float)($f['volume'] ?? 0);
            if ($volume <= 0) {
                $volume = $length * $width * $height;
            }
            $db->Execute(
                "INSERT INTO " . $target
                . " (title, length, width, height, weight, volume, box_type, status)"
                . " VALUES ('" . $db->prepare_input((string)($f['title'] ?? '')) . "', "
                . $length . ", " . $width . ", " . $height . ", "
                . (float)($f['weight'] ?? 0) . ", " . $volume . ", '"
                . $db->prepare_input((string)($f['box_type'] ?? 'custom_box')) . "', "
                . ((int)($f['status'] ?? 1) === 1 ? 1 : 0) . ")");
            $rows->MoveNext();
        }
    }

    private function migrateMethodSource(): void
    {
        global $db;
        $methods = $this->zenxTableName('methods');
        $regions = $this->zenxTableName('regions');
        $carriers = $this->zenxTableName('carrier_configs');
        if (!$this->tableExists($methods)
            || !in_array('source_postcode', $this->columnsOf($methods), true)) {
            return;
        }
        $configTable = $this->configTable();
        // Old module-level Store Source, read once so it can be
        // moved into methods that have no carrier source, then
        // deleted below: source belongs on the method now.
        $oldSource = ['city' => '', 'state' => '', 'postcode' => ''];
        if ($this->tableExists($configTable)) {
            $rows = $db->Execute(
                "SELECT configuration_key, configuration_value FROM " .
                $configTable . " WHERE configuration_key IN (" .
                "'MODULE_SHIPPING_ZENXELITESHIPPER_ORIGIN_CITY'," .
                "'MODULE_SHIPPING_ZENXELITESHIPPER_ORIGIN_STATE'," .
                "'MODULE_SHIPPING_ZENXELITESHIPPER_ORIGIN_POSTCODE')");
            while (!$rows->EOF) {
                $key = (string)$rows->fields['configuration_key'];
                $value = trim((string)$rows->fields['configuration_value']);
                if (str_ends_with($key, '_CITY')) {
                    $oldSource['city'] = $value;
                } elseif (str_ends_with($key, '_STATE')) {
                    $oldSource['state'] = strtoupper($value);
                } elseif (str_ends_with($key, '_POSTCODE')) {
                    $oldSource['postcode'] = $value;
                }
                $rows->MoveNext();
            }
        }
        $storePostcode = $oldSource['postcode'];
        // Carriers named by each method's rate tables.
        $referenced = [];
        if ($this->tableExists($regions)) {
            $rows = $db->Execute(
                "SELECT method_ref, table_of_rates FROM " . $regions);
            while (!$rows->EOF) {
                $ref = (int)$rows->fields['method_ref'];
                foreach (['ups', 'usps', 'fedex', 'freight'] as $flag) {
                    if (preg_match('/(^|[:,(])\s*' . $flag . '\b/i',
                            (string)$rows->fields['table_of_rates'])) {
                        $referenced[$ref][$flag] = true;
                    }
                }
                $rows->MoveNext();
            }
        }
        $carrierRows = [];
        if ($this->tableExists($carriers)) {
            $rows = $db->Execute(
                "SELECT method_ref, carrier, source_city, source_state," .
                " source_postcode FROM " . $carriers);
            while (!$rows->EOF) {
                $carrierRows[(int)$rows->fields['method_ref']][] = $rows->fields;
                $rows->MoveNext();
            }
        }
        $priority = ['fedex' => 4, 'ups' => 3, 'usps' => 2, 'freight' => 1];
        $rows = $db->Execute(
            "SELECT method_ref, source_city, source_state, source_postcode" .
            " FROM " . $methods);
        $methodRows = [];
        while (!$rows->EOF) {
            $methodRows[] = $rows->fields;
            $rows->MoveNext();
        }
        foreach ($methodRows as $method) {
            $ref = (int)$method['method_ref'];
            $city = trim((string)($method['source_city'] ?? ''));
            $state = strtoupper(trim((string)($method['source_state'] ?? '')));
            $postcode = trim((string)($method['source_postcode'] ?? ''));
            if ($postcode !== '' && ($city === '' || $state === '')
                && $oldSource['postcode'] !== ''
                && strcasecmp($postcode, $oldSource['postcode']) === 0) {
                // ZIP-only store source: complete city/state from
                // the old module source before it is deleted.
                $city = $city !== '' ? $city : $oldSource['city'];
                $state = $state !== '' ? $state : $oldSource['state'];
                $db->Execute(
                    "UPDATE " . $methods .
                    " SET source_city = '" . $db->prepare_input($city) . "'," .
                    " source_state = '" . $db->prepare_input($state) . "'" .
                    " WHERE method_ref = " . $ref);
            }
            if ($postcode === '') {
                $best = null;
                $bestScore = null;
                foreach (($carrierRows[$ref] ?? []) as $candidate) {
                    $cPostcode = trim((string)($candidate['source_postcode'] ?? ''));
                    if ($cPostcode === '') {
                        continue;
                    }
                    $cCity = trim((string)($candidate['source_city'] ?? ''));
                    $cState = strtoupper(trim((string)($candidate['source_state'] ?? '')));
                    $carrier = strtolower(trim((string)($candidate['carrier'] ?? '')));
                    $score = [
                        !empty($referenced[$ref][$carrier]) ? 1 : 0,
                        ($cCity !== '' && preg_match('/^[A-Z]{2}$/', $cState)) ? 1 : 0,
                        ($storePostcode === ''
                            || strcasecmp($cPostcode, $storePostcode) !== 0) ? 1 : 0,
                        $priority[$carrier] ?? 0,
                    ];
                    if ($bestScore === null || $score > $bestScore) {
                        $bestScore = $score;
                        $best = [$cCity, $cState, $cPostcode];
                    }
                }
                if ($best === null) {
                    // No carrier source: the old module Store
                    // Source becomes this method's own source
                    // (editable/cloneable from here on).
                    if ($oldSource['postcode'] === '') {
                        continue;
                    }
                    $best = [$oldSource['city'], $oldSource['state'],
                        $oldSource['postcode']];
                }
                [$city, $state, $postcode] = $best;
                if (!preg_match('/^[A-Z]{2}$/', $state)) {
                    $state = '';
                }
                if ($oldSource['postcode'] !== ''
                    && strcasecmp($postcode, $oldSource['postcode']) === 0) {
                    $city = $city !== '' ? $city : $oldSource['city'];
                    $state = $state !== '' ? $state : $oldSource['state'];
                }
                $db->Execute(
                    "UPDATE " . $methods .
                    " SET source_city = '" . $db->prepare_input($city) . "'," .
                    " source_state = '" . $db->prepare_input($state) . "'," .
                    " source_postcode = '" . $db->prepare_input($postcode) . "'" .
                    " WHERE method_ref = " . $ref .
                    " AND (source_postcode IS NULL OR source_postcode = '')");
            }
            if ($postcode === '') {
                continue;
            }
            if ($this->tableExists($carriers)) {
                $db->Execute(
                    "UPDATE " . $carriers .
                    " SET source_city = '" . $db->prepare_input($city) . "'," .
                    " source_state = '" . $db->prepare_input($state) . "'," .
                    " source_postcode = '" . $db->prepare_input($postcode) . "'" .
                    " WHERE method_ref = " . $ref);
            }
            if ($this->tableExists($regions)
                && in_array('source_postcode', $this->columnsOf($regions), true)) {
                // Fill only blank region centres: a region's own
                // source is its radius centre (several radius
                // regions per method, e.g. vendor branches) and
                // must never be overwritten by the method source.
                $db->Execute(
                    "UPDATE " . $regions .
                    " SET source_postcode = '" . $db->prepare_input($postcode) . "'" .
                    " WHERE method_ref = " . $ref .
                    " AND (source_postcode IS NULL OR source_postcode = '')");
            }
        }
        // Source lives on methods now: remove the old
        // module-level Store Source settings so they no longer
        // show on Modules > Shipping > zenX Elite Shipper.
        if ($this->tableExists($configTable)) {
            $db->Execute(
                "DELETE FROM " . $configTable .
                " WHERE configuration_key IN (" .
                "'MODULE_SHIPPING_ZENXELITESHIPPER_ORIGIN_NAME'," .
                "'MODULE_SHIPPING_ZENXELITESHIPPER_ORIGIN_ADDRESS'," .
                "'MODULE_SHIPPING_ZENXELITESHIPPER_ORIGIN_CITY'," .
                "'MODULE_SHIPPING_ZENXELITESHIPPER_ORIGIN_STATE'," .
                "'MODULE_SHIPPING_ZENXELITESHIPPER_ORIGIN_POSTCODE'," .
                "'MODULE_SHIPPING_ZENXELITESHIPPER_ORIGIN_COUNTRY'," .
                "'MODULE_SHIPPING_ZENXELITESHIPPER_ORIGIN_PHONE')");
        }
    }

    /** Shared install/upgrade steps (idempotent). Elite only:
     *  zenX Shipping tables, settings, triggers and registration
     *  are never modified — at most read for the conversion copy. */
    private function installOrUpgrade(): void
    {
        $this->ensureSchema();
        $this->ensureEliteSchema();
        $this->migrateFreightActionName();
        $this->ensureModuleSettings();
        $this->ensureEliteSettings();
        $this->copyConversionFromZenxShipping();
        $this->migrateMethodSource();
        $this->migrateBoxes();
        $this->registerAdminPage();
    }

    protected function executeInstall()
    {
        $this->installOrUpgrade();
        parent::executeInstall();
    }

    protected function executeUpgrade($oldVersion)
    {
        $this->installOrUpgrade();
        parent::executeUpgrade($oldVersion);
    }

    protected function executeUninstall()
    {
        global $db;
        // Elite only: deregister the Elite admin page/profile
        // access and remove Elite module configuration (carrier
        // credentials included). Elite tables and product
        // columns/data are retained on purpose (see purge SQL);
        // zenX Shipping tables are untouched.
        zen_deregister_admin_pages(['modulesZenxEliteShipper',
            'modulesZenxEliteShipperBoxes',
            'toolsZenxEliteShipper']);
        $profilesTable = defined('TABLE_ADMIN_PAGES_TO_PROFILES')
            ? TABLE_ADMIN_PAGES_TO_PROFILES
            : $this->dbPrefix() . 'admin_pages_to_profiles';
        $db->Execute("DELETE FROM " . $profilesTable .
            " WHERE page_key IN ('modulesZenxEliteShipper',"
            . " 'modulesZenxEliteShipperBoxes',"
            . " 'toolsZenxEliteShipper')");
        $configTable = defined('TABLE_CONFIGURATION')
            ? TABLE_CONFIGURATION
            : $this->dbPrefix() . 'configuration';
        $installed = $db->Execute(
            "SELECT configuration_value FROM " . $configTable .
            " WHERE configuration_key = 'MODULE_SHIPPING_INSTALLED' LIMIT 1"
        );
        if (!$installed->EOF) {
            $list = array_filter(array_map('trim',
                explode(';', (string)$installed->fields['configuration_value'])));
            $list = array_values(array_diff($list, ['zenxeliteshipper.php']));
            $db->Execute(
                "UPDATE " . $configTable .
                " SET configuration_value = '" . $db->prepare_input(implode(';', $list)) . "'" .
                " WHERE configuration_key = 'MODULE_SHIPPING_INSTALLED'"
            );
        }
        $db->Execute(
            "DELETE FROM " . $configTable .
            " WHERE configuration_key LIKE 'MODULE_SHIPPING_ZENXELITESHIPPER_%'"
        );
        parent::executeUninstall();
    }
}

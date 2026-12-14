<?php
/**
 * zenX Print Labels manager.
 * Buy & print ShipStation API v2 parcel labels from admin Orders > Edit.
 * Quote first, confirm cost, then buy. Demo mode = mock, no API call.
 * @license GNU General Public License v2.0
 */
class JnsPrintLabelsManager
{
    const API_BASE = 'https://api.shipstation.com';

    public static function ensureSchema()
    {
        global $db;
        $db->Execute("CREATE TABLE IF NOT EXISTS zenx_labels (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            orders_id INT NOT NULL,
            label_id VARCHAR(64) NOT NULL DEFAULT '',
            shipment_id VARCHAR(64) NOT NULL DEFAULT '',
            carrier VARCHAR(64) NOT NULL DEFAULT '',
            service VARCHAR(128) NOT NULL DEFAULT '',
            tracking_number VARCHAR(128) NOT NULL DEFAULT '',
            cost DECIMAL(10,2) NOT NULL DEFAULT 0,
            currency VARCHAR(8) NOT NULL DEFAULT 'USD',
            status VARCHAR(32) NOT NULL DEFAULT 'purchased',
            label_pdf LONGTEXT NULL,
            idempotency_key VARCHAR(64) NOT NULL,
            admin_id INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            voided_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_idem (idempotency_key),
            KEY idx_order (orders_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS zenx_labels_audit (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            orders_id INT NOT NULL DEFAULT 0,
            label_row_id INT NOT NULL DEFAULT 0,
            admin_id INT NOT NULL DEFAULT 0,
            admin_name VARCHAR(128) NOT NULL DEFAULT '',
            action VARCHAR(64) NOT NULL DEFAULT '',
            detail VARCHAR(512) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id), KEY idx_order (orders_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS zenx_labels_settings (
            setting_key VARCHAR(64) NOT NULL,
            setting_value TEXT NULL,
            PRIMARY KEY (setting_key)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    }

    public static function setting($key, $default = '')
    {
        global $db;
        self::ensureSchema();
        $r = $db->Execute("SELECT setting_value FROM zenx_labels_settings WHERE setting_key='" . zen_db_input($key) . "' LIMIT 1");
        return (!$r->EOF) ? (string)$r->fields['setting_value'] : $default;
    }
    public static function setSetting($key, $value)
    {
        global $db;
        self::ensureSchema();
        $db->Execute("INSERT INTO zenx_labels_settings (setting_key, setting_value) VALUES ('" .
            zen_db_input($key) . "','" . zen_db_input($value) . "') ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
    }
    public static function demoMode() { return self::setting('demo_mode', '0') === '1'; }

    private static function adminProfile()
    {
        global $db;
        $id = (int)($_SESSION['admin_id'] ?? 0);
        if ($id <= 0) return 0;
        $r = $db->Execute("SELECT admin_profile FROM " . TABLE_ADMIN . " WHERE admin_id=" . $id . " LIMIT 1");
        return $r->EOF ? 0 : (int)$r->fields['admin_profile'];
    }
    public static function allowed()
    {
        $profiles = array_filter(array_map('intval', explode(',', self::setting('allowed_profiles', '1'))));
        return in_array(self::adminProfile(), $profiles, true);
    }
    private static function adminName()
    {
        global $db;
        $id = (int)($_SESSION['admin_id'] ?? 0);
        $r = $db->Execute("SELECT admin_name FROM " . TABLE_ADMIN . " WHERE admin_id=" . $id . " LIMIT 1");
        return $r->EOF ? '' : (string)$r->fields['admin_name'];
    }
    private static function audit($oID, $rowId, $action, $detail)
    {
        global $db;
        $db->Execute("INSERT INTO zenx_labels_audit (orders_id,label_row_id,admin_id,admin_name,action,detail,created_at) VALUES (" .
            (int)$oID . "," . (int)$rowId . "," . (int)($_SESSION['admin_id'] ?? 0) . ",'" .
            zen_db_input(self::adminName()) . "','" . zen_db_input($action) . "','" .
            zen_db_input(substr($detail, 0, 512)) . "',NOW())");
    }
    public static function recentAudit($limit = 50)
    {
        global $db; self::ensureSchema(); $rows = [];
        $r = $db->Execute("SELECT * FROM zenx_labels_audit ORDER BY id DESC LIMIT " . (int)$limit);
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        return $rows;
    }
    private static function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

    private static function apiKey()
    {
        if (defined('MODULE_SHIPPING_SHIPSTATION_RATES_V2_API_KEY') && MODULE_SHIPPING_SHIPSTATION_RATES_V2_API_KEY !== '') {
            return MODULE_SHIPPING_SHIPSTATION_RATES_V2_API_KEY;
        }
        global $db;
        $r = $db->Execute("SELECT configuration_value FROM " . TABLE_CONFIGURATION .
            " WHERE configuration_key='MODULE_SHIPPING_SHIPSTATION_RATES_V2_API_KEY' LIMIT 1");
        return $r->EOF ? '' : (string)$r->fields['configuration_value'];
    }

    private static function api($method, $path, $payload = null)
    {
        $key = self::apiKey();
        if ($key === '') return ['ok' => false, 'error' => 'ShipStation v2 API key not configured (zenX Shipping settings).'];
        $ch = curl_init(self::API_BASE . $path);
        $headers = ['api-key: ' . $key, 'Content-Type: application/json', 'Accept: application/json'];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45,
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($payload !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) return ['ok' => false, 'error' => 'ShipStation connection error: ' . $err];
        $data = json_decode($body, true);
        if ($code < 200 || $code >= 300) {
            $msg = is_array($data) ? ($data['message'] ?? json_encode($data)) : substr($body, 0, 300);
            return ['ok' => false, 'error' => 'ShipStation HTTP ' . $code . ': ' . $msg, 'data' => $data];
        }
        return ['ok' => true, 'data' => $data];
    }

    public static function orderData($oID)
    {
        global $db;
        $r = $db->Execute("SELECT * FROM " . TABLE_ORDERS . " WHERE orders_id=" . (int)$oID . " LIMIT 1");
        if ($r->EOF) return null;
        $o = $r->fields;
        $weight = 0; $dims = [12, 12, 12];
        $hasDims = false;
        $cols = $db->Execute("SHOW COLUMNS FROM " . TABLE_PRODUCTS . " LIKE 'products_length'");
        if (!$cols->EOF) $hasDims = true;
        $sql = "SELECT op.products_quantity, p.products_weight" .
            ($hasDims ? ", p.products_length, p.products_width, p.products_height" : "") .
            " FROM " . TABLE_ORDERS_PRODUCTS . " op LEFT JOIN " . TABLE_PRODUCTS .
            " p ON p.products_id=op.products_id WHERE op.orders_id=" . (int)$oID;
        $pr = $db->Execute($sql);
        while (!$pr->EOF) {
            $weight += (float)($pr->fields['products_weight'] ?? 0) * (float)$pr->fields['products_quantity'];
            if ($hasDims) {
                $dims[0] = max($dims[0], (float)($pr->fields['products_length'] ?? 0));
                $dims[1] = max($dims[1], (float)($pr->fields['products_width'] ?? 0));
                $dims[2] = max($dims[2], (float)($pr->fields['products_height'] ?? 0));
            }
            $pr->MoveNext();
        }
        if ($weight <= 0) $weight = 1;
        $shipMethod = '';
        $tr = $db->Execute("SELECT title FROM " . TABLE_ORDERS_TOTAL . " WHERE orders_id=" . (int)$oID . " AND class='ot_shipping' LIMIT 1");
        if (!$tr->EOF) $shipMethod = (string)$tr->fields['title'];
        return ['order' => $o, 'weight' => round($weight, 2), 'dims' => $dims, 'ship_method' => $shipMethod];
    }

    private static function shipTo($o)
    {
        $country = trim((string)($o['delivery_country'] ?? ''));
        $code = 'US';
        if (strlen($country) === 2) $code = strtoupper($country);
        elseif ($country !== '' && strcasecmp($country, 'United States') !== 0) {
            global $db;
            $r = $db->Execute("SELECT countries_iso_code_2 FROM " . TABLE_COUNTRIES .
                " WHERE countries_name='" . zen_db_input($country) . "' LIMIT 1");
            if (!$r->EOF) $code = $r->fields['countries_iso_code_2'];
        }
        return [
            'name' => trim(($o['delivery_name'] ?? '') ?: ($o['customers_name'] ?? '')),
            'company_name' => (string)($o['delivery_company'] ?? ''),
            'phone' => (string)($o['customers_telephone'] ?? ''),
            'email' => (string)($o['customers_email_address'] ?? ''),
            'address_line1' => (string)($o['delivery_street_address'] ?? ''),
            'address_line2' => (string)($o['delivery_suburb'] ?? ''),
            'city_locality' => (string)($o['delivery_city'] ?? ''),
            'state_province' => (string)($o['delivery_state'] ?? ''),
            'postal_code' => (string)($o['delivery_postcode'] ?? ''),
            'country_code' => $code,
            'address_residential_indicator' => 'unknown',
        ];
    }
    private static function shipFrom()
    {
        $addr = defined('STORE_NAME_ADDRESS') ? STORE_NAME_ADDRESS : '';
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n|<br\s*\/?>/i', $addr))));
        return [
            'name' => self::setting('ship_from_name', defined('STORE_NAME') ? STORE_NAME : ''),
            'phone' => self::setting('ship_from_phone', ''),
            'address_line1' => self::setting('ship_from_street', $lines[1] ?? ''),
            'city_locality' => self::setting('ship_from_city', ''),
            'state_province' => self::setting('ship_from_state', defined('STORE_ZONE') ? '' : ''),
            'postal_code' => self::setting('ship_from_postcode', ''),
            'country_code' => self::setting('ship_from_country', 'US'),
            'address_residential_indicator' => 'no',
        ];
    }
    private static function packagesFromPost()
    {
        $count = max(1, min(20, (int)($_POST['pkg_count'] ?? 1)));
        $w = max(0.01, (float)($_POST['pkg_weight'] ?? 1));
        $l = max(1, (float)($_POST['pkg_length'] ?? 12));
        $wd = max(1, (float)($_POST['pkg_width'] ?? 12));
        $h = max(1, (float)($_POST['pkg_height'] ?? 12));
        $pkgs = [];
        for ($i = 0; $i < $count; $i++) {
            $pkgs[] = [
                'weight' => ['value' => $w, 'unit' => 'pound'],
                'dimensions' => ['unit' => 'inch', 'length' => $l, 'width' => $wd, 'height' => $h],
            ];
        }
        return $pkgs;
    }

    /** Returns ['ok'=>bool,'message'=>str] or null. Streams PDF for reprint/buy-print. */
    public static function handlePost($oID)
    {
        self::ensureSchema();
        if (!self::allowed()) return ['ok' => false, 'message' => 'Print Labels: your admin profile is not allowed.'];
        if (!isset($_POST['securityToken']) || !hash_equals((string)($_SESSION['securityToken'] ?? ''), (string)$_POST['securityToken'])) {
            return ['ok' => false, 'message' => 'Print Labels: security token mismatch, try again.'];
        }
        $action = (string)($_POST['jns_pl_action'] ?? '');
        $data = self::orderData($oID);
        if (!$data) return ['ok' => false, 'message' => 'Print Labels: order not found.'];

        if ($action === 'quote') {
            $pkgs = self::packagesFromPost();
            $shipment = ['ship_to' => self::shipTo($data['order']), 'ship_from' => self::shipFrom(), 'packages' => $pkgs];
            if (self::demoMode()) {
                $rates = [
                    ['rate_id' => 'demo-ups-ground', 'carrier_id' => 'demo-ups', 'service_code' => 'ups_ground',
                     'service_type' => 'UPS Ground (DEMO)', 'shipping_amount' => ['amount' => 12.34, 'currency' => 'USD'], 'delivery_days' => 3],
                    ['rate_id' => 'demo-usps-ga', 'carrier_id' => 'demo-usps', 'service_code' => 'usps_ground_advantage',
                     'service_type' => 'USPS Ground Advantage (DEMO)', 'shipping_amount' => ['amount' => 8.56, 'currency' => 'USD'], 'delivery_days' => 4],
                ];
            } else {
                $res = self::api('POST', '/v2/rates', ['shipment' => $shipment]);
                if (!$res['ok']) return ['ok' => false, 'message' => 'Print Labels quote failed: ' . $res['error']];
                $rates = $res['data']['rate_response']['rates'] ?? ($res['data']['rates'] ?? []);
                if (!$rates) return ['ok' => false, 'message' => 'Print Labels: no rates returned. Check ship-from address in Tools > Print Labels.'];
            }
            $_SESSION['jns_pl_quote_' . $oID] = ['shipment' => $shipment, 'rates' => $rates, 'time' => time()];
            self::audit($oID, 0, 'quote', count($rates) . ' rates' . (self::demoMode() ? ' (demo)' : ''));
            return ['ok' => true, 'message' => 'Print Labels: ' . count($rates) . ' rate(s) quoted. Pick one, confirm cost, then Buy & Print.'];
        }

        if ($action === 'buy') {
            $idem = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_POST['idem'] ?? ''));
            if ($idem === '') return ['ok' => false, 'message' => 'Print Labels: missing idempotency key.'];
            global $db;
            $existing = $db->Execute("SELECT * FROM zenx_labels WHERE idempotency_key='" . zen_db_input($idem) . "' LIMIT 1");
            if (!$existing->EOF) {
                return ['ok' => true, 'message' => 'Print Labels: label already purchased (tracking ' .
                    $existing->fields['tracking_number'] . '). Use Reprint.'];
            }
            $quote = $_SESSION['jns_pl_quote_' . $oID] ?? null;
            if (!$quote || time() - (int)$quote['time'] > 1800) {
                return ['ok' => false, 'message' => 'Print Labels: quote expired. Get rates again before buying.'];
            }
            $rateId = (string)($_POST['rate_id'] ?? '');
            $rate = null;
            foreach ($quote['rates'] as $r) if ((string)($r['rate_id'] ?? '') === $rateId) $rate = $r;
            if (!$rate) return ['ok' => false, 'message' => 'Print Labels: pick a quoted rate first.'];
            $cost = (float)($rate['shipping_amount']['amount'] ?? 0);
            if (empty($_POST['confirm_cost']) || abs((float)($_POST['confirm_amount'] ?? -1) - $cost) > 0.005) {
                return ['ok' => false, 'message' => 'Print Labels: confirm the exact cost $' . number_format($cost, 2) . ' before buying.'];
            }
            $shipment = $quote['shipment'];
            $shipment['carrier_id'] = $rate['carrier_id'];
            $shipment['service_code'] = $rate['service_code'];
            $shipment['validate_address'] = 'no_validation';

            if (self::demoMode()) {
                $labelId = 'demo-' . substr(md5($idem), 0, 12);
                $tracking = 'DEMO' . strtoupper(substr(md5($idem . 't'), 0, 10));
                $pdf = self::demoPdf($oID, $rate['service_type'], $tracking);
                $shipmentId = 'demo-shipment';
            } else {
                $res = self::api('POST', '/v2/labels', [
                    'shipment' => $shipment,
                    'label_format' => self::setting('label_format', 'pdf'),
                    'label_layout' => self::setting('label_layout', '4x6'),
                ]);
                if (!$res['ok']) return ['ok' => false, 'message' => 'Print Labels buy failed: ' . $res['error']];
                $d = $res['data'];
                $labelId = (string)($d['label_id'] ?? '');
                $shipmentId = (string)($d['shipment_id'] ?? '');
                $tracking = (string)($d['tracking_number'] ?? '');
                $cost = (float)($d['shipment_cost']['amount'] ?? $cost);
                $pdf = '';
                $href = $d['label_download']['href'] ?? '';
                if ($href !== '') {
                    $ch = curl_init($href);
                    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45,
                        CURLOPT_HTTPHEADER => ['api-key: ' . self::apiKey()]]);
                    $pdf = (string)curl_exec($ch);
                    curl_close($ch);
                }
            }
            $db->Execute("INSERT INTO zenx_labels (orders_id,label_id,shipment_id,carrier,service,tracking_number,cost,currency,status,label_pdf,idempotency_key,admin_id,created_at) VALUES (" .
                (int)$oID . ",'" . zen_db_input($labelId) . "','" . zen_db_input($shipmentId) . "','" .
                zen_db_input((string)$rate['carrier_id']) . "','" . zen_db_input((string)($rate['service_type'] ?? $rate['service_code'])) . "','" .
                zen_db_input($tracking) . "'," . number_format($cost, 2, '.', '') . ",'USD','purchased','" .
                zen_db_input(base64_encode($pdf)) . "','" . zen_db_input($idem) . "'," .
                (int)($_SESSION['admin_id'] ?? 0) . ",NOW())");
            $rowId = (int)$db->Insert_ID();
            self::audit($oID, $rowId, 'buy', $rate['service_type'] . ' $' . number_format($cost, 2) . ' tracking ' . $tracking . (self::demoMode() ? ' (demo)' : ''));
            unset($_SESSION['jns_pl_quote_' . $oID]);

            if (!empty($_POST['mark_shipped'])) {
                $statusId = (int)self::setting('shipped_status_id', '6');
                $db->Execute("UPDATE " . TABLE_ORDERS . " SET orders_status=" . $statusId .
                    ", last_modified=NOW() WHERE orders_id=" . (int)$oID);
                $db->Execute("INSERT INTO " . TABLE_ORDERS_STATUS_HISTORY .
                    " (orders_id,orders_status_id,date_added,customer_notified,comments) VALUES (" .
                    (int)$oID . "," . $statusId . ",NOW(),0,'" .
                    zen_db_input('Label purchased: ' . $rate['service_type'] . ' tracking ' . $tracking) . "')");
                self::audit($oID, $rowId, 'mark_shipped', 'status ' . $statusId);
            }
            if ($pdf !== '' && !empty($_POST['print_now'])) self::streamPdf($pdf, 'label-order-' . $oID . '.pdf');
            return ['ok' => true, 'message' => 'Label purchased: ' . $rate['service_type'] . ' $' .
                number_format($cost, 2) . ' tracking ' . $tracking . '. Use Reprint to print.'];
        }

        if ($action === 'reprint' || $action === 'void') {
            global $db;
            $rowId = (int)($_POST['label_row_id'] ?? 0);
            $r = $db->Execute("SELECT * FROM zenx_labels WHERE id=" . $rowId . " AND orders_id=" . (int)$oID . " LIMIT 1");
            if ($r->EOF) return ['ok' => false, 'message' => 'Print Labels: label not found.'];
            if ($action === 'reprint') {
                $pdf = base64_decode((string)$r->fields['label_pdf']);
                if ($pdf === '') return ['ok' => false, 'message' => 'Print Labels: no stored PDF for this label.'];
                self::audit($oID, $rowId, 'reprint', (string)$r->fields['tracking_number']);
                self::streamPdf($pdf, 'label-order-' . $oID . '.pdf');
            }
            // void
            if ($r->fields['status'] === 'voided') return ['ok' => false, 'message' => 'Print Labels: already voided.'];
            if (!self::demoMode() && strpos((string)$r->fields['label_id'], 'demo-') !== 0) {
                $res = self::api('PUT', '/v2/labels/' . urlencode($r->fields['label_id']) . '/void');
                if (!$res['ok']) return ['ok' => false, 'message' => 'Print Labels void failed: ' . $res['error']];
            }
            $db->Execute("UPDATE zenx_labels SET status='voided', voided_at=NOW() WHERE id=" . $rowId);
            self::audit($oID, $rowId, 'void', (string)$r->fields['tracking_number']);
            return ['ok' => true, 'message' => 'Label voided: ' . $r->fields['tracking_number']];
        }
        return null;
    }

    private static function streamPdf($pdf, $filename)
    {
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
        exit;
    }
    private static function demoPdf($oID, $service, $tracking)
    {
        $text = 'DEMO LABEL - NOT VALID FOR SHIPPING';
        $lines = [$text, 'Order ' . $oID, $service, 'Tracking ' . $tracking];
        $content = "BT /F1 16 Tf 40 720 Td";
        foreach ($lines as $i => $line) {
            $esc = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line);
            $content .= ($i ? ' 0 -28 Td' : '') . " ($esc) Tj";
        }
        $content .= ' ET';
        $objs = [];
        $objs[] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objs[] = '<< /Type /Pages /Kids [3 0 R] /Count 1 >>';
        $objs[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 432 288] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>';
        $objs[] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "\nendstream";
        $objs[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';
        $pdf = "%PDF-1.4\n"; $offsets = [];
        foreach ($objs as $i => $obj) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n" . $obj . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $off) $pdf .= sprintf("%010d 00000 n \n", $off);
        $pdf .= "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
        return $pdf;
    }

    public static function renderPanel($oID)
    {
        self::ensureSchema();
        if (!self::allowed()) return '';
        global $db;
        $data = self::orderData($oID);
        if (!$data) return '';
        $o = $data['order'];
        $token = self::e($_SESSION['securityToken'] ?? '');
        $formAction = zen_href_link(FILENAME_ORDERS, 'oID=' . (int)$oID . '&action=edit');
        $quote = $_SESSION['jns_pl_quote_' . $oID] ?? null;
        $idem = bin2hex(random_bytes(16));

        $labels = [];
        $r = $db->Execute("SELECT * FROM zenx_labels WHERE orders_id=" . (int)$oID . " ORDER BY id DESC");
        while (!$r->EOF) { $labels[] = $r->fields; $r->MoveNext(); }

        $h = '<div id="zenx-print-labels" style="border:1px solid #b6c6d6;border-radius:8px;padding:14px;margin:16px 0;background:#f4f8fc">';
        $h .= '<h3 style="margin-top:0">Print Label' . (self::demoMode() ? ' <span style="color:#b00">(DEMO MODE - no real labels)</span>' : '') . '</h3>';
        $h .= '<p>Ship to: <strong>' . self::e($o['delivery_name']) . '</strong>, ' .
            self::e($o['delivery_street_address'] . ', ' . $o['delivery_city'] . ', ' . $o['delivery_state'] . ' ' . $o['delivery_postcode']) .
            ($data['ship_method'] ? '<br>Customer chose: ' . self::e(strip_tags($data['ship_method'])) : '') . '</p>';

        // Quote form
        $h .= '<form method="post" action="' . $formAction . '#zenx-print-labels">';
        $h .= '<input type="hidden" name="securityToken" value="' . $token . '">';
        $h .= '<input type="hidden" name="jns_pl_action" value="quote">';
        $h .= '<label>Packages <input type="number" name="pkg_count" value="1" min="1" max="20" style="width:60px"></label> ';
        $h .= '<label>Weight lb each <input type="number" step="0.01" name="pkg_weight" value="' . self::e($data['weight']) . '" style="width:80px"></label> ';
        $h .= '<label>L <input type="number" step="0.1" name="pkg_length" value="' . self::e($data['dims'][0]) . '" style="width:60px"></label> ';
        $h .= '<label>W <input type="number" step="0.1" name="pkg_width" value="' . self::e($data['dims'][1]) . '" style="width:60px"></label> ';
        $h .= '<label>H <input type="number" step="0.1" name="pkg_height" value="' . self::e($data['dims'][2]) . '" style="width:60px"></label> ';
        $h .= '<button type="submit" class="btn btn-default">Get Rates</button></form>';

        // Buy form from quote
        if ($quote && !empty($quote['rates'])) {
            $h .= '<form method="post" action="' . $formAction . '#zenx-print-labels" target="_blank" style="margin-top:10px">';
            $h .= '<input type="hidden" name="securityToken" value="' . $token . '">';
            $h .= '<input type="hidden" name="jns_pl_action" value="buy">';
            $h .= '<input type="hidden" name="idem" value="' . $idem . '">';
            $h .= '<input type="hidden" name="print_now" value="1">';
            foreach ($quote['rates'] as $i => $rate) {
                $amt = (float)($rate['shipping_amount']['amount'] ?? 0);
                $h .= '<div><label><input type="radio" name="rate_id" value="' . self::e($rate['rate_id']) . '"' .
                    ($i === 0 ? ' checked' : '') . ' data-amount="' . number_format($amt, 2, '.', '') . '"> ' .
                    self::e($rate['service_type'] ?? $rate['service_code']) . ' - <strong>$' . number_format($amt, 2) . '</strong>' .
                    (!empty($rate['delivery_days']) ? ' (' . (int)$rate['delivery_days'] . ' days)' : '') . '</label></div>';
            }
            $firstAmt = number_format((float)($quote['rates'][0]['shipping_amount']['amount'] ?? 0), 2, '.', '');
            $h .= '<p><label>Confirm cost $ <input type="number" step="0.01" name="confirm_amount" id="jns-pl-amount" value="' . $firstAmt . '" style="width:90px"></label> ';
            $h .= '<label><input type="checkbox" name="confirm_cost" value="1"> Yes, buy this label</label> ';
            $h .= '<label><input type="checkbox" name="mark_shipped" value="1" checked> Mark order shipped</label></p>';
            $h .= '<button type="submit" class="btn btn-primary">Buy &amp; Print Label</button>';
            $h .= '<script>document.querySelectorAll("#zenx-print-labels input[name=rate_id]").forEach(function(r){r.addEventListener("change",function(){document.getElementById("jns-pl-amount").value=r.dataset.amount;});});</script>';
            $h .= '</form>';
        }

        // Existing labels
        if ($labels) {
            $h .= '<h4>Labels for this order</h4><table class="table table-condensed"><thead><tr><th>When</th><th>Service</th><th>Tracking</th><th>Cost</th><th>Status</th><th></th></tr></thead><tbody>';
            foreach ($labels as $lab) {
                $h .= '<tr><td>' . self::e(substr($lab['created_at'], 0, 16)) . '</td><td>' . self::e($lab['service']) .
                    '</td><td>' . self::e($lab['tracking_number']) . '</td><td>$' . number_format((float)$lab['cost'], 2) .
                    '</td><td>' . self::e($lab['status']) . '</td><td>';
                $h .= '<form method="post" action="' . $formAction . '" target="_blank" style="display:inline">' .
                    '<input type="hidden" name="securityToken" value="' . $token . '">' .
                    '<input type="hidden" name="jns_pl_action" value="reprint">' .
                    '<input type="hidden" name="label_row_id" value="' . (int)$lab['id'] . '">' .
                    '<button type="submit" class="btn btn-default btn-xs">Reprint</button></form> ';
                if ($lab['status'] !== 'voided') {
                    $h .= '<form method="post" action="' . $formAction . '#zenx-print-labels" style="display:inline" onsubmit="return confirm(\'Void this label?\')">' .
                        '<input type="hidden" name="securityToken" value="' . $token . '">' .
                        '<input type="hidden" name="jns_pl_action" value="void">' .
                        '<input type="hidden" name="label_row_id" value="' . (int)$lab['id'] . '">' .
                        '<button type="submit" class="btn btn-danger btn-xs">Void</button></form>';
                }
                $h .= '</td></tr>';
            }
            $h .= '</tbody></table>';
        }
        $h .= '</div>';
        return $h;
    }
}

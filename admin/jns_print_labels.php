<?php
/** zenX Print Labels — settings + audit. Buying happens on Orders > Edit. */
require 'includes/application_top.php';
global $db, $messageStack;
require_once dirname(__DIR__) . '/admin/includes/classes/JnsPrintLabelsManager.php';
JnsPrintLabelsManager::ensureSchema();
function jpl_e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['securityToken']) || !hash_equals((string)($_SESSION['securityToken'] ?? ''), (string)$_POST['securityToken'])) {
        $messageStack->add_session('Security token mismatch.', 'error');
        zen_redirect(zen_href_link(FILENAME_JNS_PRINT_LABELS));
    }
    $fields = ['allowed_profiles','ship_from_name','ship_from_phone','ship_from_street','ship_from_city',
        'ship_from_state','ship_from_postcode','ship_from_country','label_format','label_layout','shipped_status_id'];
    foreach ($fields as $f) JnsPrintLabelsManager::setSetting($f, trim((string)($_POST[$f] ?? '')));
    JnsPrintLabelsManager::setSetting('demo_mode', !empty($_POST['demo_mode']) ? '1' : '0');
    $messageStack->add_session('Print Labels settings saved.', 'success');
    zen_redirect(zen_href_link(FILENAME_JNS_PRINT_LABELS));
}
$token = zen_draw_hidden_field('securityToken', $_SESSION['securityToken'] ?? '');
$val = function ($k, $d = '') { return jpl_e(JnsPrintLabelsManager::setting($k, $d)); };
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head><?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?></head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid">
<h1>Print Labels</h1>
<p>Buy &amp; print ShipStation labels on <strong>Customers &rarr; Orders &rarr; Edit</strong>, in the
<strong>Print Label</strong> panel. Quote first, confirm the exact cost, then buy.
Uses the ShipStation v2 API key from zenX Shipping settings. Demo mode uses mock rates/labels and never calls ShipStation.</p>
<form method="post" action="<?php echo zen_href_link(FILENAME_JNS_PRINT_LABELS); ?>">
<?php echo $token; ?>
<p><label><input type="checkbox" name="demo_mode" value="1"<?php echo JnsPrintLabelsManager::demoMode() ? ' checked' : ''; ?>>
 Demo mode (mock rates + demo PDF, no real purchase)</label></p>
<p><label>Admin profiles allowed <input type="text" name="allowed_profiles" value="<?php echo $val('allowed_profiles','1'); ?>"></label> <small>1 = Superuser</small></p>
<h3>Ship-from address</h3>
<p><label>Name <input type="text" name="ship_from_name" size="40" value="<?php echo $val('ship_from_name', defined('STORE_NAME') ? STORE_NAME : ''); ?>"></label></p>
<p><label>Phone <input type="text" name="ship_from_phone" value="<?php echo $val('ship_from_phone'); ?>"></label></p>
<p><label>Street <input type="text" name="ship_from_street" size="40" value="<?php echo $val('ship_from_street'); ?>"></label></p>
<p><label>City <input type="text" name="ship_from_city" value="<?php echo $val('ship_from_city'); ?>"></label>
<label>State <input type="text" name="ship_from_state" size="4" value="<?php echo $val('ship_from_state'); ?>"></label>
<label>Postcode <input type="text" name="ship_from_postcode" size="10" value="<?php echo $val('ship_from_postcode'); ?>"></label>
<label>Country <input type="text" name="ship_from_country" size="4" value="<?php echo $val('ship_from_country','US'); ?>"></label></p>
<p><label>Label format <input type="text" name="label_format" size="8" value="<?php echo $val('label_format','pdf'); ?>"></label>
<label>Layout <input type="text" name="label_layout" size="8" value="<?php echo $val('label_layout','4x6'); ?>"></label>
<label>Shipped status ID <input type="text" name="shipped_status_id" size="4" value="<?php echo $val('shipped_status_id','6'); ?>"></label></p>
<p><button type="submit" class="btn btn-primary">Save Settings</button></p>
</form>
<h2>Recent activity</h2>
<table class="table table-condensed table-striped"><thead><tr><th>When</th><th>Order</th><th>Who</th><th>Action</th><th>Detail</th></tr></thead><tbody>
<?php foreach (JnsPrintLabelsManager::recentAudit(50) as $row) { ?>
<tr><td><?php echo jpl_e(substr($row['created_at'],0,16)); ?></td>
<td><a href="<?php echo zen_href_link(FILENAME_ORDERS,'oID='.(int)$row['orders_id'].'&action=edit'); ?>"><?php echo (int)$row['orders_id']; ?></a></td>
<td><?php echo jpl_e($row['admin_name']); ?></td><td><?php echo jpl_e($row['action']); ?></td><td><?php echo jpl_e($row['detail']); ?></td></tr>
<?php } ?>
</tbody></table>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body></html>

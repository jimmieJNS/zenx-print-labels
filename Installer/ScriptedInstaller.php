<?php
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;
/** zenX Print Labels installer. @license GNU General Public License v2.0 */
class ScriptedInstaller extends ScriptedInstallBase
{
    protected function executeInstall()
    {
        global $db;
        if (!defined('IS_ADMIN_FLAG')) define('IS_ADMIN_FLAG', true);
        require_once dirname(__DIR__) . '/admin/includes/classes/JnsPrintLabelsManager.php';
        JnsPrintLabelsManager::ensureSchema();
        zen_deregister_admin_pages(['toolsJnsPrintLabels']);
        zen_register_admin_page('toolsJnsPrintLabels', 'BOX_TOOLS_JNS_PRINT_LABELS',
            'FILENAME_JNS_PRINT_LABELS', '', 'tools', 'Y', 29);
        $db->Execute("INSERT IGNORE INTO " . TABLE_ADMIN_PAGES_TO_PROFILES .
            " (profile_id, page_key) VALUES (1, 'toolsJnsPrintLabels')");
        parent::executeInstall();
    }
    protected function executeUninstall()
    {
        zen_deregister_admin_pages(['toolsJnsPrintLabels']);
        parent::executeUninstall();
    }
}

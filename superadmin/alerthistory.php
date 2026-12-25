<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/layout.php';

use TradingCard101\Auth;
use TradingCard101\DealAlerts;
use TradingCard101\Kit;

Auth::requireAdmin();

// The same history members see, always in full.
$AH_AREA = 'admin';
$AH_FULL = true;
$AH_KIT  = true; // show the manual "Send to Kit" button on each alert

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_kit') {
    csrf_verify();
    $cfg = kit_config($config['kit'] ?? []);

    // A TEST button must never mail the list, whatever auto-send is set to.
    // Forcing this to 0 makes Kit file the broadcast as a draft every time.
    $cfg['send_after_minutes'] = 0;

    if (!Kit::hasKey($cfg)) {
        flash('error', 'No Kit API key found. Add one in Settings, or as \'api_key\' in the \'kit\' block of config.php.');
    } else {
        $row = DealAlerts::emailById($pdo, (int) ($_POST['id'] ?? 0));
        if (!$row || !$row['items']) {
            flash('error', 'That alert is no longer in the history, or its detail was not recorded.');
        } else {
            [$ok, $msg] = Kit::broadcast($cfg, $row['items']);
            flash($ok ? 'success' : 'error', $ok ? $msg . ' It is a DRAFT — open Kit to review and send it.' : $msg);
        }
    }
    redirect('/superadmin/alerthistory.php');
}

require __DIR__ . '/../src/alert_history_page.php';

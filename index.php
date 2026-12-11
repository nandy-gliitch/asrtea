<?php
// Tea Consumption System - Abadahigwa SACCO Rutsiro HQ
// PHP 7.4+ and pdo_sqlite required. Use HTTPS in production.

const PRICE = 500; // RWF per person per day
const HR_EMAILS = ['niyonkurucyizeren@gmail.com'];
const DAF_EMAILS = ['nayellmutesi@gmail.com'];
const SERVER_EMAILS = ['niyigenaedrickbevan2025@gmail.com'];
// CHANGE THIS to a long, random secret BEFORE deployment.
// It is only used once to create the first HR account, then setup is disabled.
const INITIAL_SETUP_KEY = 'CHANGE-THIS-TO-A-LONG-RANDOM-SECRET';
const DB_FILE = __DIR__ . '/data/tea.sqlite';
const MAX_GUESTS_PER_DAY = 50;

date_default_timezone_set('Africa/Kigali');
$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => $isHttps
]);
session_start();

if (!is_dir(dirname(DB_FILE))) {
    mkdir(dirname(DB_FILE), 0750, true);
    file_put_contents(dirname(DB_FILE) . '/.htaccess', "Require all denied\nDeny from all\n");
}
$db = new PDO('sqlite:' . DB_FILE);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("
    CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY,
        name TEXT NOT NULL,
        email TEXT NOT NULL UNIQUE,
        pass TEXT NOT NULL,
        role TEXT NOT NULL,
        created TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS signs (
        id INTEGER PRIMARY KEY,
        user_id INTEGER NOT NULL,
        d TEXT NOT NULL,
        at TEXT NOT NULL,
        UNIQUE(user_id,d)
    );
    CREATE TABLE IF NOT EXISTS days (
        d TEXT PRIMARY KEY,
        server_id INTEGER,
        at TEXT
    );
    CREATE TABLE IF NOT EXISTS guest_counts (
        d TEXT PRIMARY KEY,
        guest_count INTEGER NOT NULL DEFAULT 0,
        updated_by INTEGER,
        at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS guest_records (
        id INTEGER PRIMARY KEY,
        d TEXT NOT NULL,
        guest_name TEXT NOT NULL,
        organization TEXT NOT NULL DEFAULT '',
        created_by INTEGER,
        created_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS guest_audit (
        id INTEGER PRIMARY KEY,
        d TEXT NOT NULL,
        action TEXT NOT NULL,
        details TEXT NOT NULL,
        changed_by INTEGER,
        changed_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS app_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL, updated_by INTEGER, updated_at TEXT NOT NULL);
");
$db->exec("CREATE TABLE IF NOT EXISTS tea_prices (id INTEGER PRIMARY KEY, effective_from TEXT NOT NULL UNIQUE, price INTEGER NOT NULL, changed_by INTEGER, changed_at TEXT NOT NULL)");
$db->prepare("INSERT OR IGNORE INTO app_settings(setting_key,setting_value,updated_by,updated_at) VALUES('tea_price',?,?,?)")->execute([(string)PRICE,null,date('c')]);
$legacyPrice = max(1, (int)$db->query("SELECT setting_value FROM app_settings WHERE setting_key='tea_price'")->fetchColumn());
$db->prepare("INSERT OR IGNORE INTO tea_prices(effective_from,price,changed_by,changed_at) VALUES('1900-01-01',?,NULL,?)")->execute([$legacyPrice,date('c')]);
function teaPriceFor($db, $date) {
    $q=$db->prepare('SELECT price FROM tea_prices WHERE effective_from<=? ORDER BY effective_from DESC LIMIT 1');
    $q->execute([$date]);
    $v=$q->fetchColumn();
    return max(1,(int)($v===false?PRICE:$v));
}
$teaPrice = teaPriceFor($db, date('Y-m-d'));
// Safe schema upgrades for databases created by earlier versions.
$cols = $db->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC);
$colNames = array_column($cols, 'name');
if (!in_array('active', $colNames, true)) $db->exec('ALTER TABLE users ADD COLUMN active INTEGER NOT NULL DEFAULT 1');
if (!in_array('position', $colNames, true)) $db->exec("ALTER TABLE users ADD COLUMN position TEXT NOT NULL DEFAULT 'Staff member'");
if (!in_array('branch_id', $colNames, true)) $db->exec('ALTER TABLE users ADD COLUMN branch_id INTEGER');
$signCols = $db->query('PRAGMA table_info(signs)')->fetchAll(PDO::FETCH_ASSOC);
if (!in_array('branch_id', array_column($signCols, 'name'), true)) $db->exec('ALTER TABLE signs ADD COLUMN branch_id INTEGER');
// Head Office-only edition: retain old branch users and attendance, but consolidate them into Head Office.
$db->exec("UPDATE users SET role='staff', branch_id=NULL WHERE role IN ('branch_manager','branch_staff')");
$db->exec('UPDATE users SET branch_id=NULL');
$db->exec('UPDATE signs SET branch_id=NULL');

function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function csrf() {
    if (empty($_SESSION['t'])) $_SESSION['t'] = bin2hex(random_bytes(32));
    return $_SESSION['t'];
}
function check() {
    if (!hash_equals($_SESSION['t'] ?? '', $_POST['t'] ?? '')) {
        http_response_code(400);
        exit('Invalid request. Please reload the page and try again.');
    }
}
function isWork($d) { return (int)date('N', strtotime($d)) <= 5; }
function me() {
    global $db;
    if (empty($_SESSION['uid'])) return null;
    $s = $db->prepare('SELECT * FROM users WHERE id=? AND active=1');
    $s->execute([$_SESSION['uid']]);
    return $s->fetch(PDO::FETCH_ASSOC) ?: null;
}
function isAdmin($u) { return $u && in_array($u['role'], ['hr', 'daf'], true); }
function isHr($u) { return $u && $u['role'] === 'hr'; }
function signForDate($uid, $d) {
    global $db;
    if (!validDate($d) || $d > date('Y-m-d') || !isWork($d)) return false;
    $s = $db->prepare('INSERT OR IGNORE INTO signs(user_id,d,at,branch_id) VALUES(?,?,?,NULL)');
    $s->execute([$uid, $d, date('c')]);
    return $s->rowCount() > 0;
}
function setupAllowed($db) {
    $count = (int)$db->query("SELECT COUNT(*) FROM users WHERE role='hr'")->fetchColumn();
    return $count === 0;
}
function validDate($d) { return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false; }

$msg = '';
$act = $_GET['a'] ?? '';
$setupMode = setupAllowed($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check();
    $p = $_POST['do'] ?? '';
    $flashViews = ['add_user'=>'add-employee','set_price'=>'pricing','guest_count'=>'guests','add_guest'=>'guests','delete_guest'=>'guests','change_password'=>'security','reset_password'=>'accounts','toggle_user'=>'accounts','update_user'=>'accounts','delete_user'=>'accounts','edit_hr_name'=>'profile','sign_tea'=>null,'undo'=>null,'deliver'=>'delivery'];
    if (array_key_exists($p, $flashViews)) {
        $targetView = $flashViews[$p];
        if ($targetView === null) { $currentUser = me(); $targetView = ($currentUser && in_array($currentUser['role'], ['hr','daf'], true)) ? 'signature' : 'sign-tea'; }
        $_SESSION['flash_view'] = $targetView;
    }

    // One-time first-HR setup. Public staff self-registration is disabled.
    if ($p === 'initial_hr' && $setupMode) {
        $name = trim($_POST['name'] ?? '');
        $mail = strtolower(trim($_POST['email'] ?? ''));
        $pw = $_POST['password'] ?? '';
        $key = $_POST['setup_key'] ?? '';
        if (!hash_equals(INITIAL_SETUP_KEY, $key) ||
            $name === '' ||
            !filter_var($mail, FILTER_VALIDATE_EMAIL) ||
            !in_array($mail, HR_EMAILS, true) ||
            strlen($pw) < 12) {
            $msg = 'Setup failed. Check the authorized HR email, setup key, and password (minimum 12 characters).';
        } else {
            try {
                $db->prepare("INSERT INTO users(name,email,pass,role,created) VALUES(?,?,?,?,?)")
                   ->execute([$name, $mail, password_hash($pw, PASSWORD_DEFAULT), 'hr', date('c')]);
                $msg = 'First HR account created. You can now sign in.';
                $act = 'login';
                $setupMode = false;
            } catch (PDOException $x) {
                $msg = 'That email is already registered.';
            }
        }
    } elseif ($p === 'login') {
        $s = $db->prepare('SELECT * FROM users WHERE email=?');
        $s->execute([strtolower(trim($_POST['email'] ?? ''))]);
        $u = $s->fetch(PDO::FETCH_ASSOC);
        if ($u && (int)($u['active'] ?? 1) === 1 && password_verify($_POST['password'] ?? '', $u['pass'])) {
            session_regenerate_id(true);
            $_SESSION['uid'] = $u['id'];
            header('Location: ./');
            exit;
        }
        $msg = 'Wrong email/password, or this account has been deactivated. Contact HR.';
        $act = 'login';
    } elseif ($p === 'logout') {
        $_SESSION = [];
        session_destroy();
        header('Location: ./');
        exit;
    } elseif ($u = me()) {
        if ($p === 'add_user' && isHr($u)) {
            $name = trim($_POST['name'] ?? '');
            $mail = strtolower(trim($_POST['email'] ?? ''));
            $pw = $_POST['password'] ?? '';
            $role = $_POST['role'] ?? 'staff';
            $position = trim($_POST['position'] ?? 'Staff member');
            $allowedPositions = ['Staff member','Managing Director','Head of Operation','Head of Credits','Customer Care','Cashier','Credit Officer','Operations Officer','IT','Internal Auditor','Senior Risk and Compliance','Recovery Officer','Treasurer','Accountant','Loan Analyst','Senior Internal Auditor','Other'];
            if ($name === '' || !filter_var($mail, FILTER_VALIDATE_EMAIL) || strlen($pw) < 12 || !in_array($position, $allowedPositions, true)) {
                $_SESSION['flash'] = 'Please enter a full name, valid email, password of at least 12 characters and a valid Head Office position.';
            } elseif (!in_array($role, ['staff', 'server', 'daf'], true)) {
                $_SESSION['flash'] = 'Invalid account role.';
            } elseif (in_array($mail, HR_EMAILS, true)) {
                $_SESSION['flash'] = 'HR accounts cannot be created from this screen.';
            } else {
                try {
                    $db->prepare('INSERT INTO users(name,email,pass,role,created,position,branch_id) VALUES(?,?,?,?,?,?,NULL)')
                       ->execute([$name, $mail, password_hash($pw, PASSWORD_DEFAULT), $role, date('c'), $position]);
                    $_SESSION['flash'] = 'Employee account created successfully. Give the login details directly to the staff member.';
                } catch (PDOException $x) {
                    $_SESSION['flash'] = 'This email is already registered.';
                }
            }
        } elseif ($p === 'set_price' && isHr($u)) {
            $newPrice = filter_var($_POST['tea_price'] ?? null, FILTER_VALIDATE_INT);
            $effective = $_POST['effective_from'] ?? date('Y-m-d');
            if ($newPrice === false || $newPrice < 1 || $newPrice > 100000 || !validDate($effective) || $effective < date('Y-m-d')) {
                $_SESSION['flash'] = 'Enter a valid price (1–100,000 RWF) and an effective date today or later.';
            } else {
                $db->prepare('INSERT INTO tea_prices(effective_from,price,changed_by,changed_at) VALUES(?,?,?,?) ON CONFLICT(effective_from) DO UPDATE SET price=excluded.price,changed_by=excluded.changed_by,changed_at=excluded.changed_at')->execute([$effective,$newPrice,$u['id'],date('c')]);
                $db->prepare("UPDATE app_settings SET setting_value=?,updated_by=?,updated_at=? WHERE setting_key='tea_price'")->execute([(string)teaPriceFor($db,date('Y-m-d')),$u['id'],date('c')]);
                $_SESSION['flash'] = 'Price schedule saved: '.number_format($newPrice).' RWF per person from '.date('d M Y',strtotime($effective)).'. Earlier reports keep their original rates.';
            }
        } elseif ($p === 'guest_count' && isAdmin($u)) {
            $d = $_POST['guest_date'] ?? date('Y-m-d');
            $count = filter_var($_POST['guest_count'] ?? null, FILTER_VALIDATE_INT);
            $namedQ = $db->prepare('SELECT COUNT(*) FROM guest_records WHERE d=?'); $namedQ->execute([$d]);
            $namedCount = (int)$namedQ->fetchColumn();
            if (!validDate($d) || $count === false || $count < 0 || ($count + $namedCount) > MAX_GUESTS_PER_DAY) {
                $_SESSION['flash'] = 'Enter a valid date; named guests plus additional unnamed guests cannot exceed 50.';
            } else {
                $oldQ = $db->prepare('SELECT guest_count FROM guest_counts WHERE d=?'); $oldQ->execute([$d]);
                $oldCount = (int)($oldQ->fetchColumn() ?: 0);
                $db->prepare('INSERT OR REPLACE INTO guest_counts(d,guest_count,updated_by,at) VALUES(?,?,?,?)')
                   ->execute([$d, $count, $u['id'], date('c')]);
                $db->prepare('INSERT INTO guest_audit(d,action,details,changed_by,changed_at) VALUES(?,?,?,?,?)')
                   ->execute([$d, 'UPDATE_UNNAMED_GUEST_COUNT', "Unnamed guest count changed from $oldCount to $count", $u['id'], date('c')]);
                $_SESSION['flash'] = "Additional guest count saved for $d.";
            }
        } elseif ($p === 'add_guest' && isHr($u)) {
            $gd = $_POST['guest_date'] ?? date('Y-m-d');
            $gn = trim($_POST['guest_name'] ?? ''); $org = trim($_POST['organization'] ?? '');
            $cntQ = $db->prepare('SELECT COUNT(*) FROM guest_records WHERE d=?'); $cntQ->execute([$gd]);
            $namedCount = (int)$cntQ->fetchColumn();
            $baseQ = $db->prepare('SELECT guest_count FROM guest_counts WHERE d=?'); $baseQ->execute([$gd]);
            $baseCount = (int)($baseQ->fetchColumn() ?: 0);
            if (!validDate($gd) || $gn === '' || ($namedCount + $baseCount) >= MAX_GUESTS_PER_DAY) {
                $_SESSION['flash'] = 'Enter a guest name and ensure the total guest count does not exceed 50.';
            } else {
                $db->prepare('INSERT INTO guest_records(d,guest_name,organization,created_by,created_at) VALUES(?,?,?,?,?)')->execute([$gd,$gn,$org,$u['id'],date('c')]);
                $db->prepare('INSERT INTO guest_audit(d,action,details,changed_by,changed_at) VALUES(?,?,?,?,?)')->execute([$gd,'ADD_GUEST',"Added guest: $gn; organization: $org",$u['id'],date('c')]);
                $_SESSION['flash'] = 'Guest added successfully.';
            }
        } elseif ($p === 'delete_guest' && isHr($u)) {
            $gid = (int)($_POST['guest_id'] ?? 0); $q=$db->prepare('SELECT * FROM guest_records WHERE id=?'); $q->execute([$gid]); $gr=$q->fetch(PDO::FETCH_ASSOC);
            if ($gr) {
                $db->prepare('DELETE FROM guest_records WHERE id=?')->execute([$gid]);
                $db->prepare('INSERT INTO guest_audit(d,action,details,changed_by,changed_at) VALUES(?,?,?,?,?)')->execute([$gr['d'],'DELETE_GUEST',"Removed guest: {$gr['guest_name']}; organization: {$gr['organization']}",$u['id'],date('c')]);
                $_SESSION['flash'] = 'Guest record removed.';
            }
        } elseif ($p === 'change_password') {
            $old=$_POST['old_password'] ?? ''; $new=$_POST['new_password'] ?? '';
            if (!password_verify($old,$u['pass']) || strlen($new)<12) $_SESSION['flash']='Current password is incorrect or new password is shorter than 12 characters.';
            else { $db->prepare('UPDATE users SET pass=? WHERE id=?')->execute([password_hash($new,PASSWORD_DEFAULT),$u['id']]); $_SESSION['flash']='Password changed successfully.'; }
        } elseif ($p === 'edit_hr_name' && isHr($u)) {
            $newName=trim($_POST['new_name'] ?? '');
            if ($newName==='') $_SESSION['flash']='Enter your full name.';
            else { $db->prepare('UPDATE users SET name=? WHERE id=?')->execute([$newName,$u['id']]); $_SESSION['flash']='Your name was updated.'; }
        } elseif ($p === 'reset_password' && isHr($u)) {
            $target=(int)($_POST['user_id'] ?? 0); $pw=$_POST['temporary_password'] ?? '';
            if (strlen($pw)<12 || $target===$u['id']) $_SESSION['flash']='Use at least 12 characters. HR cannot reset their own password here; use Change password.';
            else { $q=$db->prepare('UPDATE users SET pass=? WHERE id=? AND role<>"hr"'); $q->execute([password_hash($pw,PASSWORD_DEFAULT),$target]); $_SESSION['flash']=$q->rowCount()?'Password reset. Share the temporary password privately and ask the employee to change it.':'Account not found or not eligible.'; }
        } elseif ($p === 'toggle_user' && isHr($u)) {
            $target=(int)($_POST['user_id'] ?? 0); $active=(int)($_POST['active'] ?? 0);
            if ($target!==$u['id']) { $q=$db->prepare('UPDATE users SET active=? WHERE id=? AND role<>"hr"'); $q->execute([$active?1:0,$target]); $_SESSION['flash']=$q->rowCount()?'Employee account status updated.':'Account not found or not eligible.'; }
        } elseif ($p === 'update_user' && isHr($u)) {
            $target=(int)($_POST['user_id'] ?? 0); $name=trim($_POST['name'] ?? ''); $email=strtolower(trim($_POST['email'] ?? '')); $position=trim($_POST['position'] ?? '');
            $allowedPositions = ['Staff member','Managing Director','Head of Operation','Head of Credits','Customer Care','Cashier','Credit Officer','Operations Officer','IT','Internal Auditor','Senior Risk and Compliance','Recovery Officer','Treasurer','Accountant','Loan Analyst','Senior Internal Auditor','Other'];
            if ($target<1 || $name==='' || !filter_var($email,FILTER_VALIDATE_EMAIL) || !in_array($position,$allowedPositions,true)) $_SESSION['flash']='Enter a valid full name, official email and position.';
            else { try { $q=$db->prepare('UPDATE users SET name=?,email=?,position=? WHERE id=? AND role<>"hr"'); $q->execute([$name,$email,$position,$target]); $_SESSION['flash']=$q->rowCount()?'Employee details updated successfully.':'No changes were made, or the employee account was not found.'; } catch (PDOException $x) { $_SESSION['flash']='That email address is already used by another account. No changes were saved.'; } }
        } elseif ($p === 'delete_user' && isHr($u)) {
            $target=(int)($_POST['user_id'] ?? 0);
            if ($target<1 || $target===$u['id']) $_SESSION['flash']='This account cannot be deleted.';
            else { $q=$db->prepare('SELECT role FROM users WHERE id=? AND role<>"hr"'); $q->execute([$target]); $exists=$q->fetchColumn(); if (!$exists) $_SESSION['flash']='Employee account not found or not eligible.'; else { $refs=$db->prepare('SELECT (SELECT COUNT(*) FROM signs WHERE user_id=?)+(SELECT COUNT(*) FROM days WHERE server_id=?)'); $refs->execute([$target,$target]); if ((int)$refs->fetchColumn()>0) { $db->prepare('UPDATE users SET active=0 WHERE id=?')->execute([$target]); $_SESSION['flash']='This employee has attendance or delivery history, so the account was deactivated instead of deleted. Historical records were preserved.'; } else { $db->prepare('DELETE FROM users WHERE id=? AND role<>"hr"')->execute([$target]); $_SESSION['flash']='Employee account deleted.'; } } }
        } elseif ($p === 'sign_tea' && in_array($u['role'], ['staff', 'hr', 'daf'], true)) {
            $selectedDate = $_POST['tea_date'] ?? '';
            if (!validDate($selectedDate) || $selectedDate > date('Y-m-d')) {
                $_SESSION['flash'] = 'Choose a valid date that is not in the future.';
            } elseif (!isWork($selectedDate)) {
                $_SESSION['flash'] = 'Tea signatures are only recorded Monday to Friday.';
            } else {
                $_SESSION['flash'] = signForDate($u['id'], $selectedDate)
                    ? '😊 Thank you for signing! We hope you enjoyed your tea. Have a wonderful day!' 
                    : 'You have already signed for tea on that date.';
            }
        } elseif ($p === 'undo' && in_array($u['role'], ['staff', 'hr', 'daf'], true)) {
            $selectedDate = $_POST['tea_date'] ?? '';
            if (validDate($selectedDate) && $selectedDate <= date('Y-m-d')) {
                $db->prepare('DELETE FROM signs WHERE user_id=? AND d=?')->execute([$u['id'], $selectedDate]);
                $_SESSION['flash'] = 'Your tea signature was removed for ' . $selectedDate . '.';
            } else {
                $_SESSION['flash'] = 'Invalid date selected.';
            }
        } elseif ($p === 'deliver' && $u['role'] === 'server' && isWork(date('Y-m-d'))) {
            $db->prepare('INSERT OR REPLACE INTO days(d,server_id,at) VALUES(?,?,?)')
               ->execute([date('Y-m-d'), $u['id'], date('c')]);
            $_SESSION['flash'] = 'Delivery signed for today.';
        }
        header('Location: ./?view=' . rawurlencode($_SESSION['flash_view'] ?? 'dashboard'));
        exit;
    }
}

$u = me();
$flash = $_SESSION['flash'] ?? '';
$flashView = $_SESSION['flash_view'] ?? '';
unset($_SESSION['flash'], $_SESSION['flash_view']);

// CSV export (HR/DAF only). Includes one guest summary row for each date with guests.
if ($u && isAdmin($u) && ($_GET['csv'] ?? '') !== '') {
    $m = preg_match('/^\d{4}-\d{2}$/', $_GET['csv']) ? $_GET['csv'] : date('Y-m');
    $s = $db->prepare("
        SELECT s.d, u.name, u.email, s.at,
               (SELECT v.name FROM days y JOIN users v ON v.id=y.server_id WHERE y.d=s.d) AS srv
        FROM signs s JOIN users u ON u.id=s.user_id
        WHERE s.branch_id IS NULL AND substr(s.d,1,7)=?
        ORDER BY s.d,s.at
    ");
    $s->execute([$m]);
    $staffRows = $s->fetchAll(PDO::FETCH_ASSOC);
    $g = $db->prepare("SELECT x.d, COALESCE(gc.guest_count,0)+COALESCE(gr.named_n,0) AS guest_count FROM (SELECT d FROM guest_counts WHERE substr(d,1,7)=? UNION SELECT d FROM guest_records WHERE substr(d,1,7)=?) x LEFT JOIN guest_counts gc ON gc.d=x.d LEFT JOIN (SELECT d,COUNT(*) named_n FROM guest_records GROUP BY d) gr ON gr.d=x.d WHERE COALESCE(gc.guest_count,0)+COALESCE(gr.named_n,0)>0 ORDER BY x.d");
    $g->execute([$m,$m]);
    $guestRows = $g->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=tea-$m.csv");
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['Date', 'Day', 'Category', 'Name / Description', 'Email', 'Time', 'Delivery', 'People', 'Cost RWF']);
    foreach ($staffRows as $r) {
        fputcsv($o, [$r['d'], date('l', strtotime($r['d'])), 'Staff', $r['name'], $r['email'],
            date('H:i', strtotime($r['at'])), $r['srv'], 1, teaPriceFor($db,$r['d'])]);
    }
    foreach ($guestRows as $r) {
        $srvQ = $db->prepare('SELECT v.name FROM days y JOIN users v ON v.id=y.server_id WHERE y.d=?');
        $srvQ->execute([$r['d']]);
        fputcsv($o, [$r['d'], date('l', strtotime($r['d'])), 'Guests', 'Named and unnamed guests', '',
            '', $srvQ->fetchColumn() ?: '', (int)$r['guest_count'], (int)$r['guest_count'] * teaPriceFor($db,$r['d'])]);
    }
    $namedExport=$db->prepare('SELECT d,guest_name,organization FROM guest_records WHERE substr(d,1,7)=? ORDER BY d,guest_name');
    $namedExport->execute([$m]);
    foreach($namedExport->fetchAll(PDO::FETCH_ASSOC) as $gr) fputcsv($o, [$gr['d'],date('l',strtotime($gr['d'])),'Named guest',$gr['guest_name'],$gr['organization'],'','','1',teaPriceFor($db,$gr['d'])]);
    fputcsv($o, []);
    fputcsv($o, ['MONTHLY SUMMARY', 'Staff servings', 'Staff cost RWF', 'Guest servings', 'Guest cost RWF']);
    $csvStaffCost=0; foreach($staffRows as $sr) $csvStaffCost+=teaPriceFor($db,$sr['d']);
    $csvGuestCost=0; foreach($guestRows as $gr) $csvGuestCost+=(int)$gr['guest_count']*teaPriceFor($db,$gr['d']);
    fputcsv($o, ['Total', count($staffRows), $csvStaffCost, array_sum(array_column($guestRows,'guest_count')), $csvGuestCost]);
    fclose($o);
    exit;
}
?>
<?php
// Printable official reports. The browser can save this page as PDF.
if ($u && isAdmin($u) && in_array($_GET['print'] ?? ($_GET['download'] ?? ''), ['daily','monthly'], true)) {
    $kind=$_GET['print'] ?? $_GET['download'];
    $downloadReport = isset($_GET['download']);
    $period=$kind==='daily' ? (validDate($_GET['d'] ?? '') ? $_GET['d'] : date('Y-m-d')) : (preg_match('/^\d{4}-\d{2}$/', $_GET['m'] ?? '') ? $_GET['m'] : date('Y-m'));
    if($kind==='daily'){
        $q=$db->prepare('SELECT u.name,u.position,s.at FROM signs s JOIN users u ON u.id=s.user_id WHERE s.d=? AND s.branch_id IS NULL ORDER BY s.at');$q->execute([$period]);$printStaff=$q->fetchAll(PDO::FETCH_ASSOC);
        $q=$db->prepare('SELECT guest_count FROM guest_counts WHERE d=?');$q->execute([$period]);$unnamed=(int)($q->fetchColumn()?:0);
        $q=$db->prepare('SELECT guest_name,organization FROM guest_records WHERE d=? ORDER BY guest_name');$q->execute([$period]);$printNamed=$q->fetchAll(PDO::FETCH_ASSOC);
        $guestTotal=$unnamed+count($printNamed);$staffTotal=count($printStaff);
        $q=$db->prepare('SELECT u.name FROM days d JOIN users u ON u.id=d.server_id WHERE d.d=?');$q->execute([$period]);$supplier=$q->fetchColumn()?:'________________________';
    }else{
        $q=$db->prepare("SELECT s.d,u.name,u.position,s.at FROM signs s JOIN users u ON u.id=s.user_id WHERE substr(s.d,1,7)=? AND s.branch_id IS NULL ORDER BY s.d,s.at");$q->execute([$period]);$printStaff=$q->fetchAll(PDO::FETCH_ASSOC);
        $q=$db->prepare("SELECT COALESCE((SELECT SUM(guest_count) FROM guest_counts WHERE substr(d,1,7)=?),0)+COALESCE((SELECT COUNT(*) FROM guest_records WHERE substr(d,1,7)=?),0)");$q->execute([$period,$period]);$guestTotal=(int)$q->fetchColumn();$staffTotal=count($printStaff);$printNamed=[];$unnamed=0;
    }
    if($kind==='daily') { $reportPrice=teaPriceFor($db,$period); $staffCost=$staffTotal*$reportPrice; $guestCost=$guestTotal*$reportPrice; }
    else {
        $staffCost=0; foreach($printStaff as $pr) $staffCost+=teaPriceFor($db,$pr['d']);
        $gq=$db->prepare("SELECT d,COALESCE(guest_count,0)+(SELECT COUNT(*) FROM guest_records gr WHERE gr.d=gc.d) AS n FROM guest_counts gc WHERE substr(d,1,7)=? UNION ALL SELECT gr.d,COUNT(*) FROM guest_records gr WHERE substr(gr.d,1,7)=? AND gr.d NOT IN (SELECT d FROM guest_counts) GROUP BY gr.d");
        $gq->execute([$period,$period]); $guestCost=0; foreach($gq->fetchAll(PDO::FETCH_ASSOC) as $grr) $guestCost+=(int)$grr['n']*teaPriceFor($db,$grr['d']);
        $reportPrice=null;
    }
    // Embed the full-colour logo for browser printing and PDF export.
    $logoPath = __DIR__ . '/logo.png';
    if (!is_file($logoPath)) $logoPath = __DIR__ . '/logo.webp';
    $logoMime = strtolower(pathinfo($logoPath, PATHINFO_EXTENSION)) === 'png' ? 'image/png' : 'image/webp';
    $reportLogo = 'data:' . $logoMime . ';base64,' . base64_encode((string)file_get_contents($logoPath));
    $filePeriod = preg_replace('/[^0-9-]/', '', $period);
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="color-scheme" content="light"><title>Tea <?=e($kind)?> report</title><style>
    *{-webkit-print-color-adjust:exact!important;print-color-adjust:exact!important}body{font:13px Arial,sans-serif;color:#183c2b;margin:28px}header{display:flex;align-items:center;gap:16px;border-bottom:3px solid #176b45;padding-bottom:14px}header img{width:82px;height:82px;object-fit:contain;display:block;filter:none!important;opacity:1!important;mix-blend-mode:normal!important;-webkit-print-color-adjust:exact!important;print-color-adjust:exact!important}h1{margin:0;font-size:22px;color:#14583a}h2{font-size:16px;margin:22px 0 8px}.meta{color:#60776a;margin-top:5px}.summary{display:flex;gap:12px;margin:18px 0}.box{border:1px solid #cddfd2;border-radius:8px;padding:10px;flex:1}.box b{display:block;font-size:18px;color:#176b45}table{width:100%;border-collapse:collapse;margin-top:8px}th,td{border:1px solid #d9e5dc;padding:7px;text-align:left}th{background:#edf5ef}.signatures{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:34px;margin-top:58px;padding-top:12px;page-break-inside:avoid;break-inside:avoid}.sig{border:0!important;border-radius:0;padding:0 8px 0 0;min-height:150px;background:transparent;line-height:2.15;overflow-wrap:anywhere}.sig strong{display:block;min-height:38px;margin-bottom:12px;padding-bottom:0;border:0!important;line-height:1.35}.sig .write-line{display:inline-block;min-width:110px;border-bottom:1px solid #6c8274;height:18px;vertical-align:bottom}.small{font-size:11px;color:#63776b}.print-actions{margin:18px 0}@page{size:A4;margin:12mm}@media print{html,body{margin:0!important;background:#fff!important}.print-actions{display:none!important}header,header img,th,.box,.sig{ -webkit-print-color-adjust:exact!important;print-color-adjust:exact!important}}
    
/* Executive presentation refinements */
.receipt-success{border:1px solid #b9e4c8;background:linear-gradient(135deg,#effbf2,#dff5e6);color:#145b37;border-radius:18px;padding:18px;text-align:center;font-weight:750;font-size:1.05rem;box-shadow:0 8px 24px #1d7b4520;margin-bottom:18px}.receipt-success .smile{font-size:2.2rem;display:block;margin-bottom:4px}.top{padding:14px 18px;background:#ffffffc9;border:1px solid #fff;border-radius:20px;box-shadow:0 10px 30px #143e2910}.brand img{box-shadow:0 7px 18px #174d3022}.card{border-radius:24px}.welcome{min-height:142px;background:linear-gradient(115deg,#0b402b,#14744a 60%,#36a36b);box-shadow:0 7px 0 #083a27,0 28px 48px #124b3330}.welcome-mark{box-shadow:inset 0 1px 0 #ffffff70,0 10px 25px #052e1d40}.role-nav{border-radius:18px;box-shadow:0 6px 0 #d8e8dc,0 18px 35px #17352a14}.page-heading{box-shadow:0 7px 0 #e0ece3,0 16px 30px #183d2910}.workspace-icon{box-shadow:inset 0 2px 0 #fff,0 7px 16px #174d3018}
@media(prefers-reduced-motion:no-preference){.welcome-mark{animation:floatcup 4s ease-in-out infinite}@keyframes floatcup{0%,100%{transform:translateY(0) rotate(-5deg)}50%{transform:translateY(-5px) rotate(2deg)}}}
</style></head><body><header><img src="<?=e($reportLogo)?>" alt="SACCO logo"><div><h1>ABADAHIGWA SACCO RUTSIRO</h1><div>Tea Consumption <?=e(ucfirst($kind))?> Report</div><div class="meta"><?=e($kind==='daily'?date('l, d F Y',strtotime($period)):date('F Y',strtotime($period.'-01')))?></div></div></header><?php if(!$downloadReport): ?><div class="print-actions"><button onclick="window.print()">Print / Save as PDF</button> <button type="button" onclick="downloadTeaPdf()">Download PDF</button></div><?php endif ?>
    <div class="summary"><div class="box"><b><?=number_format($staffTotal)?></b>Staff servings<br><?=number_format($staffCost)?> RWF</div><div class="box"><b><?=number_format($guestTotal)?></b>Guest servings<br><?=number_format($guestCost)?> RWF</div><div class="box"><b><?=number_format($staffCost+$guestCost)?> RWF</b>Total tea expense<br><?=($kind==='daily'?'Price: '.number_format($reportPrice).' RWF/person':'Rates are applied by their effective dates')?></div></div>
    <h2>Tea attendance details</h2><table id="report-table"><tr><th>Date</th><th>Employee / guest</th><th>Position / organization</th><th>Time</th><th>Category</th></tr>
    <?php foreach($printStaff as $r): ?><tr><td><?=e($kind==='daily'?$period:$r['d'])?></td><td><?=e($r['name'])?></td><td><?=e($r['position']??'')?></td><td><?=e(date('H:i',strtotime($r['at'])))?></td><td>Staff</td></tr><?php endforeach ?>
    <?php if($kind==='daily'): foreach($printNamed as $r): ?><tr><td><?=e($period)?></td><td><?=e($r['guest_name'])?></td><td><?=e($r['organization'])?></td><td>—</td><td>Guest</td></tr><?php endforeach; if($unnamed): ?><tr><td><?=e($period)?></td><td><?=e($unnamed)?> unnamed guests</td><td>—</td><td>—</td><td>Guest</td></tr><?php endif; endif ?>
    </table><?php if($kind==='daily'): ?><p class="small">Tea supplier / delivery recorded: <?=e($supplier)?></p><?php endif ?>
    <div class="signatures"><div class="sig"><strong>PREPARED / VERIFIED BY HR</strong>Name: <span class="write-line"></span><br>Date: <span class="write-line"></span><br><br>Signature: <span class="write-line"></span></div><div class="sig"><strong>REVIEWED BY DAF</strong>Name: <span class="write-line"></span><br>Date: <span class="write-line"></span><br><br>Signature: <span class="write-line"></span></div><div class="sig"><strong>TEA SUPPLIER</strong>Name: <span class="write-line"></span><br>Date: <span class="write-line"></span><br><br>Signature: <span class="write-line"></span></div></div>
    <p class="small" style="margin-top:30px">Generated by Abadahigwa SACCO Tea Consumption System · Official record subject to verification and signatures.</p>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.4/jspdf.plugin.autotable.min.js"></script>
<script>
async function downloadTeaPdf(){
  if(!window.jspdf || !window.jspdf.jsPDF){alert('PDF library could not load. Please check your internet connection and try again.');return;}
  const {jsPDF}=window.jspdf; const doc=new jsPDF({orientation:'portrait',unit:'mm',format:'a4'});
  const green=[20,88,58], dark=[35,55,44];
  const logo=document.querySelector('header img');
  try { doc.addImage(logo.src,'PNG',14,10,25,25); } catch(e) {}
  doc.setTextColor(...green); doc.setFont('helvetica','bold'); doc.setFontSize(16); doc.text('ABADAHIGWA SACCO RUTSIRO',44,18);
  doc.setFontSize(11); doc.text('Tea Consumption <?=e(ucfirst($kind))?> Report',44,25);
  doc.setFont('helvetica','normal'); doc.setFontSize(9); doc.setTextColor(90,110,98); doc.text('<?=e($kind==='daily'?date('l, d F Y',strtotime($period)):date('F Y',strtotime($period.'-01')))?>',44,31);
  doc.setDrawColor(23,107,69); doc.setLineWidth(0.8); doc.line(14,40,196,40);
  doc.setTextColor(...dark); doc.setFontSize(10);
  doc.text('Staff servings: <?=number_format($staffTotal)?>',14,49); doc.text('Staff cost: <?=number_format($staffCost)?> RWF',14,55);
  doc.text('Guest servings: <?=number_format($guestTotal)?>',78,49); doc.text('Guest cost: <?=number_format($guestCost)?> RWF',78,55);
  doc.setFont('helvetica','bold'); doc.text('Total expense: <?=number_format($staffCost+$guestCost)?> RWF',145,49,{maxWidth:50});
  doc.autoTable({html:'#report-table',startY:63,theme:'grid',styles:{font:'helvetica',fontSize:8,cellPadding:2.2,textColor:dark,lineColor:[215,229,220]},headStyles:{fillColor:[237,245,239],textColor:green,fontStyle:'bold'},margin:{left:14,right:14}});
  let y=doc.lastAutoTable.finalY+20; if(y>220){doc.addPage();y=25;}
  const cols=[14,78,142], titles=['PREPARED / VERIFIED BY HR','REVIEWED BY DAF','TEA SUPPLIER'];
  doc.setFontSize(8.5); doc.setTextColor(...green); doc.setFont('helvetica','bold');
  titles.forEach((t,i)=>{doc.text(t,cols[i],y,{maxWidth:53});});
  doc.setFont('helvetica','normal'); doc.setTextColor(...dark); doc.setFontSize(9);
  ['Name','Date','Signature'].forEach((label,j)=>{const yy=y+12+j*15;cols.forEach(x=>{doc.text(label+':',x,yy);doc.setDrawColor(105,125,112);doc.line(x+19,yy+1,x+55,yy+1);});});
  doc.setFontSize(7.5); doc.setTextColor(100,115,105); doc.text('Generated by Abadahigwa SACCO Tea Consumption System · Official record subject to verification and signatures.',14,282,{maxWidth:180});
  doc.save('abadahigwa-tea-<?=e($kind)?>-<?=e($filePeriod)?>.pdf');
}
</script></body></html><?php exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Tea Consumption – Abadahigwa SACCO Rutsiro</title>
<style>
:root{--bg:#eaf2ed;--card:rgba(255,255,255,.88);--tx:#153b2b;--mu:#61776a;--ac:#176b45;--ac2:#e4f2e9;--bd:#d5e5da;--ok:#237a4b;--bad:#b3392f;--gold:#d8ad52;--shadow:0 22px 48px rgba(17,63,41,.14)}
*{box-sizing:border-box}body{margin:0;background:radial-gradient(ellipse at 12% 8%,#d3eadb 0,transparent 34%),radial-gradient(ellipse at 92% 18%,#dcebe2 0,transparent 30%),linear-gradient(145deg,#f5faf6,#e8f1eb 55%,#f7faf8);background-attachment:fixed;color:var(--tx);font:15px/1.5 system-ui,-apple-system,Segoe UI,sans-serif;perspective:1400px}main{max-width:1120px;margin:0 auto;padding:24px 16px 50px}
h1{font-size:1.5rem;margin:0;color:#14583a;letter-spacing:-.03em}h2{font-size:1.08rem;margin:0 0 12px;color:#1b5d40}.sub{color:var(--mu);font-size:.88rem;margin:3px 0 0}.card{background:linear-gradient(145deg,rgba(255,255,255,.96),rgba(242,249,244,.88));border:1px solid rgba(255,255,255,.9);border-radius:22px;padding:22px;margin:0 0 20px;box-shadow:0 3px 0 rgba(255,255,255,.9) inset,0 18px 0 -12px rgba(20,82,49,.08),0 26px 50px rgba(20,65,43,.13);transform:translateZ(0);transition:transform .25s,box-shadow .25s;backdrop-filter:blur(14px)}.card:hover{transform:translateY(-3px) rotateX(.35deg);box-shadow:0 3px 0 rgba(255,255,255,.95) inset,0 22px 0 -12px rgba(20,82,49,.1),0 32px 58px rgba(20,65,43,.17)}
label{display:block;font-size:.82rem;color:var(--mu);font-weight:650;margin:9px 0 5px}input,select{width:100%;padding:11px 12px;border:1px solid #cbded1;border-radius:10px;background:#fbfdfb;color:var(--tx);font:inherit;outline:none}input:focus,select:focus{border-color:var(--ac);box-shadow:0 0 0 3px #176b4520}button,.btn{background:linear-gradient(135deg,#19764c,#105c3b);color:#fff;border:0;border-radius:10px;padding:10px 17px;font:inherit;font-weight:700;cursor:pointer;margin-top:10px;text-decoration:none;display:inline-block;box-shadow:0 5px 12px #176b4522}button:hover,.btn:hover{filter:brightness(1.06);transform:translateY(-1px)}button:disabled{opacity:.45;cursor:not-allowed;transform:none}.alt{background:#e6f2e9;color:#176b45;box-shadow:none}.tw{overflow-x:auto}table{width:100%;border-collapse:collapse;font-size:.9rem}th,td{text-align:left;padding:10px 9px;border-bottom:1px solid #e6eee8;white-space:nowrap}th{color:#60786a;background:#f5faf6;font-size:.78rem;text-transform:uppercase;letter-spacing:.04em}.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:11px;margin:14px 0}.stat{background:linear-gradient(145deg,#fff,#e5f3e9);border:1px solid #d6e9dc;border-radius:16px;padding:15px;box-shadow:0 4px 0 #d6e8db,0 12px 20px rgba(20,65,43,.08);transform:translateY(0);transition:.2s}.stat:hover{transform:translateY(-4px);box-shadow:0 7px 0 #d6e8db,0 18px 26px rgba(20,65,43,.12)}.stat b{display:block;font-size:1.35rem;color:#176b45}.stat span{font-size:.78rem;color:var(--mu)}.ok{color:var(--ok)}.bad{color:var(--bad)}.top{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:20px;padding:12px 4px}.top form{margin:0}.top button{margin:0}.brand{display:flex;align-items:center;gap:14px}.brand img{width:68px;height:68px;object-fit:contain;border-radius:50%;background:#fff;border:1px solid var(--bd);padding:3px}.formgrid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:10px;align-items:end}.note{font-size:.84rem;color:var(--mu)}.flash{border-left:4px solid var(--gold);background:#fff9e9}.welcome{display:flex;justify-content:space-between;align-items:center;gap:18px;padding:22px 24px;margin:0 0 14px;border-radius:20px;color:#fff;background:linear-gradient(120deg,#104d35,#19764c 62%,#27915e);box-shadow:0 5px 0 #0b3f2b,0 22px 36px #124b3338;transform:perspective(900px) rotateX(1.1deg)}.welcome h2{color:#fff;font-size:1.35rem;margin:4px 0}.welcome p{margin:0;color:#e0f2e7;font-size:.9rem}.eyebrow{font-size:.7rem;letter-spacing:.12em;font-weight:800;color:#c6ead3}.welcome-mark{font-size:2.6rem;background:#ffffff20;border:1px solid #ffffff40;border-radius:18px;width:68px;height:68px;display:grid;place-items:center}.live-dot{display:inline-block;width:8px;height:8px;background:#9cf0b6;border-radius:50%;margin-left:7px}.role-nav{position:sticky;top:8px;z-index:5;display:flex;align-items:center;gap:7px;flex-wrap:wrap;padding:10px;margin:0 0 18px;background:#ffffffed;border:1px solid var(--bd);border-radius:15px;box-shadow:0 5px 0 #dce9df,0 14px 26px #17352a16;backdrop-filter:blur(14px)}.role-nav a{display:inline-block;text-decoration:none;color:#245b40;background:#edf6ef;border:1px solid #dcece1;border-radius:9px;padding:8px 11px;font-size:.82rem;font-weight:700;transition:.15s}.role-nav a:hover{background:#176b45;color:#fff;border-color:#176b45}.nav-caption{font-size:.68rem;color:#819287;font-weight:800;letter-spacing:.1em;padding:0 5px}.card[id],.welcome[id]{scroll-margin-top:100px}.pill{display:inline-block;padding:3px 9px;border-radius:30px;background:var(--ac2);color:var(--ac);font-size:.78rem;font-weight:700}@media(max-width:600px){main{padding:14px 10px 35px}.card{padding:15px;border-radius:14px}.brand img{width:54px;height:54px}h1{font-size:1.2rem}.top{align-items:flex-start}}

.page-heading{display:flex;justify-content:space-between;align-items:center;padding:18px 22px;margin:0 0 18px;background:linear-gradient(135deg,#fff,#f0f8f2);border:1px solid var(--bd);border-radius:17px}.page-heading h2{font-size:1.35rem;margin:2px 0;color:#174f37}.page-heading p{margin:0;color:var(--mu);font-size:.85rem}.eyebrow-dark{font-size:.68rem;font-weight:850;letter-spacing:.13em;color:#6b8b77}.workspace-icon{display:grid;place-items:center;width:52px;height:52px;border-radius:15px;background:#e2f2e7;font-size:1.8rem}.role-nav a.active{background:linear-gradient(135deg,#176b45,#105c3b);color:#fff;border-color:#176b45;box-shadow:0 5px 12px #176b4525}
@media(min-width:900px){.stats{perspective:900px}.stat:nth-child(odd){transform:translateZ(10px)}.stat:nth-child(even){transform:translateZ(3px)}}
@media(prefers-reduced-motion:reduce){*{transition:none!important;scroll-behavior:auto!important}}
@media(min-width:900px){.stats{perspective:900px}.stat:nth-child(odd){transform:translateZ(10px)}.stat:nth-child(even){transform:translateZ(3px)}}
@media(prefers-reduced-motion:reduce){*{transition:none!important;scroll-behavior:auto!important}}

/* Premium SACCO workspace finish */
body{letter-spacing:.005em}main{max-width:1240px;margin:0 auto;padding:24px 22px 60px}.card{padding:25px 26px;margin:0 0 22px;border:1px solid rgba(207,226,214,.95);background:rgba(255,255,255,.94);box-shadow:0 3px 0 #e0ece3,0 18px 42px rgba(22,67,43,.09);backdrop-filter:blur(12px)}.card h2{font-size:1.18rem;letter-spacing:-.02em;margin:0 0 14px}.card .note{line-height:1.65;max-width:850px}.stats{gap:15px;margin:18px 0 22px}.stat{padding:18px 19px;border-radius:18px}.formgrid{gap:16px 18px}.formgrid>div{min-width:0}.formgrid label{margin:0 0 7px;font-size:.8rem;letter-spacing:.015em}.formgrid input,.formgrid select{min-height:46px;border-radius:12px}button,.btn{min-height:42px;transition:transform .18s ease,box-shadow .18s ease,filter .18s ease}.role-nav{gap:9px;padding:12px}.role-nav a{padding:9px 13px}.tw{border:1px solid #e0ebe3;border-radius:14px;background:#fff}.tw table{margin:0}.tw th{padding:13px 12px;background:#f0f7f2}.tw td{padding:12px;border-bottom:1px solid #edf2ee}.tw tr:last-child td{border-bottom:0}.tw tr:hover td{background:#f8fcf9}.flash{padding:14px 17px;border-radius:14px;margin:12px 0 18px}.receipt-success{padding:24px 20px;border-radius:20px;font-size:1.08rem}.receipt-success .smile{font-size:2.8rem}.page-heading{border-radius:18px;padding:20px 22px}.welcome{padding:26px 28px;margin-bottom:20px}.top{margin-bottom:20px}.card form{max-width:100%}.card .btn{margin-right:8px}.inline-notice{display:flex;align-items:center;gap:9px;padding:9px 12px;margin:0 0 14px;border:1px solid #e8d9a9;border-left:4px solid #c79a37;border-radius:10px;background:#fffaf0;color:#70521c;font-size:.88rem;font-weight:650;line-height:1.4}.inline-notice.notice-success{border-color:#b9e4c8;border-left-color:#26965a;background:#effbf2;color:#145b37}.notice-smile{font-size:1.2rem}.signature-panel{padding:24px;border:1px solid #dcebe0;border-radius:18px;background:linear-gradient(145deg,#fbfefc,#eff7f1)}
@media(max-width:700px){main{padding:14px 12px 38px}.card{padding:18px 15px;border-radius:17px}.welcome{padding:19px;transform:none}.role-nav{position:static}.formgrid{grid-template-columns:1fr}.stats{grid-template-columns:repeat(2,minmax(0,1fr))}.signatures{grid-template-columns:1fr;gap:16px}.sig{min-height:150px}}
</style>
</head>
<body><main>
<div class="top">
  <div class="brand"><img src="logo.webp" alt="Abadahigwa SACCO logo"><div><h1>Tea Consumption</h1><p class="sub">Abadahigwa SACCO Rutsiro – Headquarters</p></div></div>
  <?php if ($u): ?><form method="post"><input type="hidden" name="t" value="<?=e(csrf())?>"><input type="hidden" name="do" value="logout"><button class="alt">Sign out (<?=e($u['name'])?>)</button></form><?php endif ?>
</div>
<?php if ($u): ?>
<?php
$roleLabel = ['hr'=>'Human Resources (HR)','daf'=>'DAF / Finance','server'=>'Tea Server','staff'=>'Employee'][$u['role']] ?? 'User';
$view = $_GET['view'] ?? 'dashboard';
$menuMap = [
  'hr' => [['dashboard','Dashboard'],['signature','My tea signature'],['daily','Daily attendance'],['guests','Guest management'],['accounts','Staff accounts'],['add-employee','Add employee'],['monthly','Monthly reports'],['pricing','Tea price'],['profile','My profile'],['security','Security']],
  'daf' => [['dashboard','Dashboard'],['signature','My tea signature'],['daily','Daily attendance'],['guests','Guest records'],['monthly','Financial reports'],['security','Security']],
  'server' => [['delivery','Tea delivery'],['security','Security']],
  'staff' => [['sign-tea','Sign for tea'],['signature-history','My signatures'],['security','Security']]
];
$menus = $menuMap[$u['role']] ?? $menuMap['staff'];
$allowedViews = array_column($menus, 0);
if (!in_array($view, $allowedViews, true)) $view = $allowedViews[0];
$viewTitles = [];
foreach ($menus as $item) $viewTitles[$item[0]] = $item[1];
?>
<div class="welcome" id="overview"><div><span class="eyebrow">ABADAHIGWA SACCO · TEA MANAGEMENT</span><h2>Welcome, <?=e($u['name'])?></h2><p><?=e($roleLabel)?><?=!empty($u['position']) && $u['role']==='staff' ? ' · '.e($u['position']) : ''?> <span class="live-dot"></span> Signed in</p></div><div class="welcome-mark">☕</div></div>
<nav class="role-nav" aria-label="Account menu"><span class="nav-caption">YOUR MENU</span><?php foreach ($menus as $menu): ?><a class="<?=($view===$menu[0]?'active':'')?>" href="?view=<?=e($menu[0])?>"><?=e($menu[1])?></a><?php endforeach ?></nav>
<div class="page-heading"><div><span class="eyebrow-dark">WORKSPACE</span><h2><?=e($viewTitles[$view] ?? 'Dashboard')?></h2><p>Choose a menu above to open only that section.</p></div><span class="workspace-icon">☕</span></div>
<?php if ($flash && $flashView === $view && !in_array($view, ['sign-tea','signature','add-employee'], true)): ?><div class="inline-notice <?=strpos($flash,'😊')!==false?'notice-success':''?>"><?=strpos($flash,'😊')!==false?'<span class="notice-smile">😊</span>':''?><?=e($flash)?></div><?php endif ?>
<?php if ($view === 'security'): ?>
<div class="card" id="account-security"><h2>Account security</h2><form method="post" class="formgrid"><input type="hidden" name="t" value="<?=e(csrf())?>"><input type="hidden" name="do" value="change_password"><div><label>Current password</label><input type="password" name="old_password" required autocomplete="current-password"></div><div><label>New password (minimum 12 characters)</label><input type="password" name="new_password" minlength="12" required autocomplete="new-password"></div><div><button>Change password</button></div></form></div>
<?php endif ?>
<?php endif ?>
<?php if (!$u): ?>
<div class="card">
  <?php if ($setupMode): ?>
    <h2>First-time HR account setup</h2>
    <?php if ($msg): ?><div class="inline-notice"><?=e($msg)?></div><?php endif ?>
    <p class="note">Public registration is disabled. Only the authorized HR email can be used here, together with the one-time setup key configured by the system administrator.</p>
    <form method="post">
      <input type="hidden" name="t" value="<?=e(csrf())?>"><input type="hidden" name="do" value="initial_hr">
      <label>HR full name</label><input name="name" required>
      <label>Authorized HR email</label><input type="email" name="email" required>
      <label>One-time setup key</label><input type="password" name="setup_key" required>
      <label>Strong password (at least 12 characters)</label><input type="password" name="password" required minlength="12">
      <button>Create first HR account</button>
    </form>
  <?php else: ?>
    <h2>Sign in</h2>
    <?php if ($msg): ?><div class="inline-notice"><?=e($msg)?></div><?php endif ?>
    <form method="post">
      <input type="hidden" name="t" value="<?=e(csrf())?>"><input type="hidden" name="do" value="login">
      <label>Email</label><input type="email" name="email" required autocomplete="username">
      <label>Password</label><input type="password" name="password" required autocomplete="current-password">
      <button>Sign in</button>
    </form>
    <p class="sub" style="margin-top:12px">Accounts are created by HR. Self-registration is not available. Contact HR if you need access.</p>
  <?php endif ?>
</div>

<?php elseif (isAdmin($u)):
    $d = validDate($_GET['d'] ?? '') ? $_GET['d'] : date('Y-m-d');
    $m = preg_match('/^\d{4}-\d{2}$/', $_GET['m'] ?? '') ? $_GET['m'] : substr($d, 0, 7);
    $s = $db->prepare('SELECT u.name,u.email,s.at FROM signs s JOIN users u ON u.id=s.user_id WHERE s.d=? AND s.branch_id IS NULL ORDER BY s.at');
    $s->execute([$d]); $rows = $s->fetchAll(PDO::FETCH_ASSOC);
    $s = $db->prepare('SELECT v.name FROM days y JOIN users v ON v.id=y.server_id WHERE y.d=?');
    $s->execute([$d]); $srv = $s->fetchColumn();
    $s = $db->prepare("SELECT name FROM users WHERE active=1 AND role IN ('staff','hr','daf') AND branch_id IS NULL AND id NOT IN (SELECT user_id FROM signs WHERE d=? AND branch_id IS NULL) ORDER BY name");
    $s->execute([$d]); $miss = $s->fetchAll(PDO::FETCH_COLUMN);
    $s = $db->prepare('SELECT guest_count FROM guest_counts WHERE d=?');
    $s->execute([$d]); $unnamedGuestCount = (int)($s->fetchColumn() ?: 0);
    $nq=$db->prepare('SELECT COUNT(*) FROM guest_records WHERE d=?'); $nq->execute([$d]); $namedGuestCount = (int)$nq->fetchColumn();
    $guestCount = $unnamedGuestCount + $namedGuestCount;
    $s = $db->prepare("
      SELECT x.d, COALESCE(sc.n,0) AS staff_n, (COALESCE(gc.guest_count,0)+COALESCE(gr.named_n,0)) AS guests,
             (SELECT v.name FROM days y JOIN users v ON v.id=y.server_id WHERE y.d=x.d) AS srv
      FROM (
        SELECT d FROM signs WHERE branch_id IS NULL AND substr(d,1,7)=?
        UNION SELECT d FROM guest_counts WHERE substr(d,1,7)=?
        UNION SELECT d FROM guest_records WHERE substr(d,1,7)=?
      ) x
      LEFT JOIN (SELECT d,COUNT(*) n FROM signs WHERE branch_id IS NULL GROUP BY d) sc ON sc.d=x.d
      LEFT JOIN guest_counts gc ON gc.d=x.d
      LEFT JOIN (SELECT d,COUNT(*) named_n FROM guest_records GROUP BY d) gr ON gr.d=x.d
      ORDER BY x.d
    ");
    $s->execute([$m,$m,$m]); $mdays = $s->fetchAll(PDO::FETCH_ASSOC);
    $s = $db->prepare("SELECT u.id,u.name, COUNT(*) n FROM signs s JOIN users u ON u.id=s.user_id WHERE s.branch_id IS NULL AND substr(s.d,1,7)=? AND u.role IN ('staff','hr','daf') GROUP BY u.id ORDER BY n DESC,u.name");
    $s->execute([$m]); $mstaff = $s->fetchAll(PDO::FETCH_ASSOC);
    $staffTotal = array_sum(array_column($mdays, 'staff_n'));
    $guestTotal = array_sum(array_column($mdays, 'guests'));
    $staffExpense=0; $guestExpense=0;
    foreach($mdays as &$md) { $md['tea_price']=teaPriceFor($db,$md['d']); $staffExpense+=(int)$md['staff_n']*$md['tea_price']; $guestExpense+=(int)$md['guests']*$md['tea_price']; }
    unset($md);
    $tot = $staffTotal + $guestTotal;
?>
<?php if ($view === 'signature' || $view === 'dashboard'): ?>
<div class="card" id="my-signature">
  <h2>My tea signature</h2>
  <p class="note">You are signed in as an employee too. Select the date on which you took tea, then sign. You can sign once per working day; future dates and weekends are not accepted.</p>
  <?php if ($flash && $flashView === 'signature'): ?><div class="inline-notice <?=strpos($flash,'😊')!==false?'notice-success':''?>"><?=strpos($flash,'😊')!==false?'<span class="notice-smile">😊</span>':''?><?=e($flash)?></div><?php endif ?>
  <?php $myTeaDate = validDate($_GET['tea_date'] ?? '') ? $_GET['tea_date'] : date('Y-m-d'); $myTeaQ = $db->prepare('SELECT at FROM signs WHERE user_id=? AND d=? AND branch_id IS NULL'); $myTeaQ->execute([$u['id'], $myTeaDate]); $myTeaAt = $myTeaQ->fetchColumn(); ?>
  <form method="post" class="formgrid">
    <input type="hidden" name="t" value="<?=e(csrf())?>"><input type="hidden" name="do" value="sign_tea">
    <div><label>Date for tea</label><input type="date" name="tea_date" value="<?=e($myTeaDate)?>" max="<?=e(date('Y-m-d'))?>" required></div>
    <div><?php if ($myTeaAt): ?><p class="ok">✔ You signed for this date at <?=e(date('H:i', strtotime($myTeaAt)))?>.</p><?php else: ?><p class="note">Not yet signed for this date.</p><?php endif ?></div>
    <div><button <?=($myTeaAt || !isWork($myTeaDate) || $myTeaDate > date('Y-m-d')) ? 'disabled' : ''?>>Sign for Tea</button></div>
  </form>
  <?php if ($myTeaAt): ?><form method="post" onsubmit="return confirm('Remove your tea signature for this date?')"><input type="hidden" name="t" value="<?=e(csrf())?>"><input type="hidden" name="do" value="undo"><input type="hidden" name="tea_date" value="<?=e($myTeaDate)?>"><button class="alt">Remove my signature</button></form><?php endif ?>
</div>
<?php endif ?>
<?php if ($view === 'daily'): ?>
<div class="card" id="daily-report">
  <h2>Daily report</h2>
  <form method="get"><input type="hidden" name="view" value="daily"><label>Date</label><input type="date" name="d" value="<?=e($d)?>" onchange="this.form.submit()"></form><button type="button" class="btn" onclick="openReportPreview('?print=daily&amp;d=<?=e($d)?>')">View daily report</button>
  <p class="sub"><?=e(date('l, d F Y', strtotime($d)))?> · Tea rate: <?=number_format(teaPriceFor($db,$d))?> RWF/person · Delivery: <?= $srv ? e($srv) : '<span class="bad">not signed</span>' ?></p>
  <div class="stats">
    <div class="stat"><b><?=count($rows)?></b><span>Staff served</span></div>
    <div class="stat"><b><?=$guestCount?></b><span>Guests served</span></div>
    <div class="stat"><b><?=count($rows)+$guestCount?></b><span>Total people</span></div>
    <div class="stat"><b><?=number_format((count($rows)+$guestCount)*teaPriceFor($db,$d))?> RWF</b><span>Cost of the day</span></div>
    <div class="stat"><b><?=count($miss)?></b><span>Staff not signed</span></div>
  </div>
  <h2>Staff signatures</h2>
  <div class="tw"><table><tr><th>#</th><th>Receiver</th><th>Email</th><th>Time</th><th>Delivery</th></tr>
  <?php foreach ($rows as $i => $r): ?><tr><td><?=$i+1?></td><td><?=e($r['name'])?></td><td><?=e($r['email'])?></td><td><?=e(date('H:i',strtotime($r['at'])))?></td><td><?=e($srv ?: '-')?></td></tr><?php endforeach; if (!$rows) echo '<tr><td colspan="5">Nobody signed on this date.</td></tr>'; ?>
  </table></div>
  <?php if ($miss): ?><p class="sub" style="margin-top:10px">Not signed: <?=e(implode(', ',$miss))?></p><?php endif ?>
</div>

<?php endif ?>
<?php if ($view === 'guests'): ?>
<div class="card" id="guest-management">
  <h2>Guest tea registration</h2>
  <p class="note">HR and DAF can record additional unnamed guests. HR can also register each guest by name and organization. Combined maximum: 50 guests per day.</p>
  <form method="post" class="formgrid">
    <input type="hidden" name="t" value="<?=e(csrf())?>"><input type="hidden" name="do" value="guest_count">
    <div><label>Guest date</label><input type="date" name="guest_date" value="<?=e($d)?>" required></div>
    <div><label>Additional unnamed guests (0–50)</label><input type="number" name="guest_count" min="0" max="<?=MAX_GUESTS_PER_DAY?>" value="<?=$unnamedGuestCount?>" required></div>
    <div><button>Save guest count</button></div>
  </form>
</div>
<div class="card"><h2>Guest names and organizations</h2>
<?php if (isHr($u)): ?><form method="post" class="formgrid"><input type="hidden" name="t" value="<?=e(csrf())?>"><input type="hidden" name="do" value="add_guest"><div><label>Guest date</label><input type="date" name="guest_date" value="<?=e($d)?>" required></div><div><label>Guest full name</label><input name="guest_name" required></div><div><label>Organization</label><input name="organization" placeholder="Company / institution"></div><div><button>Add guest</button></div></form><?php endif ?>
<?php $gq=$db->prepare('SELECT * FROM guest_records WHERE d=? ORDER BY guest_name');$gq->execute([$d]);$namedGuests=$gq->fetchAll(PDO::FETCH_ASSOC); ?><div class="tw"><table><tr><th>#</th><th>Guest</th><th>Organization</th><?php if(isHr($u)): ?><th>Action</th><?php endif ?></tr><?php foreach($namedGuests as $gi=>$gr): ?><tr><td><?=$gi+1?></td><td><?=e($gr['guest_name'])?></td><td><?=e($gr['organization'] ?: '-')?></td><?php if(isHr($u)): ?><td><form method="post" onsubmit="return confirm('Remove this guest record?')"><input type="hidden" name="t" value="<?=e(csrf())?>"><input type="hidden" name="do" value="delete_guest"><input type="hidden" name="guest_id" value="<?=$gr['id']?>"><button class="alt">Remove</button></form></td><?php endif ?></tr><?php endforeach ?><?php if(!$namedGuests): ?><tr><td colspan="4">No named guests recorded for this date.</td></tr><?php endif ?></table></div>
<?php if(isHr($u)): ?><h2 style="margin-top:16px">Guest change history</h2><?php $aq=$db->prepare('SELECT a.*,u.name FROM guest_audit a LEFT JOIN users u ON u.id=a.changed_by WHERE a.d=? ORDER BY a.id DESC LIMIT 30');$aq->execute([$d]);$audits=$aq->fetchAll(PDO::FETCH_ASSOC); ?><div class="tw"><table><tr><th>Time</th><th>Action</th><th>Details</th><th>Changed by</th></tr><?php foreach($audits as $a): ?><tr><td><?=e(date('d M H:i',strtotime($a['changed_at'])))?></td><td><?=e($a['action'])?></td><td><?=e($a['details'])?></td><td><?=e($a['name'] ?: 'Unknown')?></td></tr><?php endforeach ?><?php if(!$audits): ?><tr><td colspan="4">No changes recorded for this date.</td></tr><?php endif ?></table></div><?php endif ?>
</div>

<?php endif ?>
<?php if ($view === 'pricing' && isHr($u)): ?>
<div class="card" id="tea-pricing"><h2>Tea price management</h2><p class="note">Schedule the price per person. Each daily, monthly, printable and CSV report uses the rate that was effective on that date, so changing the price will not rewrite previous financial records.</p><div class="stat"><b><?=number_format($teaPrice)?> RWF</b><span>Price effective today · per person</span></div><form method="post" class="formgrid"><input type="hidden" name="t" value="<?=e(csrf())?>"><input type="hidden" name="do" value="set_price"><div><label>New price (RWF per person)</label><input type="number" name="tea_price" min="1" max="100000" value="<?=$teaPrice?>" required></div><div><label>Effective from</label><input type="date" name="effective_from" min="<?=e(date('Y-m-d'))?>" value="<?=e(date('Y-m-d'))?>" required></div><div><button>Save price schedule</button></div></form><h2 style="margin-top:22px">Price history</h2><div class="tw"><table><tr><th>Effective from</th><th>Price / person</th><th>Recorded by</th><th>Saved on</th></tr><?php $ph=$db->query('SELECT p.*,u.name FROM tea_prices p LEFT JOIN users u ON u.id=p.changed_by ORDER BY p.effective_from DESC')->fetchAll(PDO::FETCH_ASSOC); foreach($ph as $pr): ?><tr><td><?=e($pr['effective_from']==='1900-01-01'?'Legacy baseline':$pr['effective_from'])?></td><td><?=number_format((int)$pr['price'])?> RWF</td><td><?=e($pr['name'] ?: 'Initial rate')?></td><td><?=e(date('d M Y H:i',strtotime($pr['changed_at'])))?></td></tr><?php endforeach ?></table></div></div>
<?php endif ?>

<?php if ($view === 'profile' && isHr($u)): ?>
<div class="card" id="hr-profile"><h2>HR profile</h2><form method="post" class="formgrid"><input type="hidden" name="t" value="<?=e(csrf())?>"><input type="hidden" name="do" value="edit_hr_name"><div><label>Your full name</label><input name="new_name" value="<?=e($u['name'])?>" required></div><div><button>Update my name</button></div></form></div>
<?php endif ?>
<?php if ($view === 'accounts' && isHr($u)): ?>
<?php $editId=(int)($_GET['edit_user'] ?? 0); $editQ=$db->prepare("SELECT * FROM users WHERE id=? AND role<>'hr'"); $editQ->execute([$editId]); $editPerson=$editQ->fetch(PDO::FETCH_ASSOC); ?>
<?php if ($editPerson): ?>
<div class="card" id="edit-employee"><h2>Edit employee details</h2><p class="note">Correct the employee's real full name, official email address and job position. Their existing tea attendance history will remain unchanged.</p>
<form method="post" class="formgrid"><input type="hidden" name="t" value="<?=e(csrf())?>"><input type="hidden" name="do" value="update_user"><input type="hidden" name="user_id" value="<?=$editPerson['id']?>">
<div><label>Full real name</label><input name="name" value="<?=e($editPerson['name'])?>" required></div><div><label>Official email</label><input type="email" name="email" value="<?=e($editPerson['email'])?>" required></div><div><label>Position</label><select name="position" required><?php $positions=['Staff member','Managing Director','Head of Operation','Head of Credits','Customer Care','Cashier','Credit Officer','Operations Officer','IT','Internal Auditor','Senior Risk and Compliance','Recovery Officer','Treasurer','Accountant','Loan Analyst','Senior Internal Auditor','Other']; foreach($positions as $pos): ?><option value="<?=e($pos)?>" <?=$editPerson['position']===$pos?'selected':''?>><?=e($pos)?></option><?php endforeach ?></select></div><div><button>Save employee changes</button> <a class="btn alt" href="?view=accounts">Cancel</a></div></form></div>
<?php endif ?>
<div class="card" id="staff-accounts"><h2>Manage employee accounts</h2><p class="note">HR can edit incorrect names, email addresses and positions, reset passwords, deactivate accounts, or delete accounts that have no attendance or delivery history. Accounts with history are deactivated instead, so reports remain accurate.</p><div class="tw"><table><tr><th>Name</th><th>Position</th><th>Email</th><th>Status</th><th>Actions</th></tr>
<?php $people=$db->query("SELECT * FROM users WHERE role<>'hr' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC); foreach($people as $person): ?><tr><td><?=e($person['name'])?></td><td><?=e($person['position'] ?? 'Staff member')?></td><td><?=e($person['email'])?></td><td><?=((int)$person['active']===1)?'<span class="pill">Active</span>':'<span class="bad">Deactivated</span>'?></td><td>
<a class="btn alt" href="?view=accounts&amp;edit_user=<?=$person['id']?>">Edit details</a>
<form method="post" class="inl"><input type="hidden" name="t" value="<?=e(csrf())?>"><input type="hidden" name="do" value="toggle_user"><input type="hidden" name="user_id" value="<?=$person['id']?>"><input type="hidden" name="active" value="<?=((int)$person['active']===1)?0:1?>"><button class="alt"><?=((int)$person['active']===1)?'Deactivate':'Reactivate'?></button></form>
<form method="post" class="inl" onsubmit="return confirm('Delete this employee account? If it has attendance history, the system will deactivate it to preserve reports.');"><input type="hidden" name="t" value="<?=e(csrf())?>"><input type="hidden" name="do" value="delete_user"><input type="hidden" name="user_id" value="<?=$person['id']?>"><button style="background:#a83232">Delete</button></form>
<form method="post" class="inl"><input type="hidden" name="t" value="<?=e(csrf())?>"><input type="hidden" name="do" value="reset_password"><input type="hidden" name="user_id" value="<?=$person['id']?>"><input type="password" name="temporary_password" minlength="12" placeholder="Temporary password" required style="width:170px"><button>Reset password</button></form></td></tr><?php endforeach ?>
</table></div></div>
<?php endif ?>
<?php if ($view === 'add-employee' && isHr($u)): ?>
<div class="card" id="add-employee">
  <?php if ($flash && $flashView === 'add-employee'): ?><div class="inline-notice notice-success">✓ <?=e($flash)?></div><?php endif ?>
  <h2>Add a staff member / account</h2>
  <p class="note">Only HR can create accounts. Create the account using the staff member's official email and give the initial password to them privately. Never create HR accounts from this form.</p>
  <form method="post" class="formgrid">
    <input type="hidden" name="t" value="<?=e(csrf())?>"><input type="hidden" name="do" value="add_user">
    <div><label>Full name</label><input name="name" required></div>
    <div><label>Official email</label><input type="email" name="email" required></div>
    <div><label>Initial password (minimum 12 characters)</label><input type="password" name="password" minlength="12" required></div>
    <div><label>Account type</label><select name="role"><option value="staff">Head Office employee</option><option value="server">Tea server</option><option value="daf">DAF / report viewer</option></select></div><div><label>Position</label><select name="position"><option>Staff member</option><option>Managing Director</option><option>Head of Operation</option><option>Head of Credits</option><option>Customer Care</option><option>Cashier</option><option>Credit Officer</option><option>Operations Officer</option><option>IT</option><option>Internal Auditor</option><option>Senior Risk and Compliance</option><option>Recovery Officer</option><option>Treasurer</option><option>Accountant</option><option>Loan Analyst</option><option>Senior Internal Auditor</option><option>Other</option></select></div>
    <div><button>Create account</button></div>
  </form>
</div>
<?php endif ?>
<?php if ($view === 'monthly'): ?>
<div class="card" id="monthly-report">
  <h2>Monthly report</h2>
  <form method="get"><input type="hidden" name="view" value="monthly"><label>Month</label><input type="month" name="m" value="<?=e($m)?>" onchange="this.form.submit()"></form><button type="button" class="btn" onclick="openReportPreview('?print=monthly&amp;m=<?=e($m)?>')">View monthly report</button>
  <div class="stats" style="margin-top:12px">
    <div class="stat"><b><?=$tot?></b><span>Total people served</span></div>
    <div class="stat"><b><?=number_format($staffExpense+$guestExpense)?> RWF</b><span>Total expenses</span></div><div class="stat"><b><?=number_format($staffExpense)?> RWF</b><span>Staff tea expenses</span></div><div class="stat"><b><?=number_format($guestExpense)?> RWF</b><span>Guest tea expenses</span></div>
    <div class="stat"><b><?=$staffTotal?></b><span>Staff servings</span></div>
    <div class="stat"><b><?=$guestTotal?></b><span>Guest servings</span></div>
    <div class="stat"><b><?=count($mdays)?></b><span>Days with records</span></div>
  </div>
  <div class="tw"><table><tr><th>Date</th><th>Day</th><th>Rate/person</th><th>Staff</th><th>Guests</th><th>Total</th><th>Staff cost</th><th>Guest cost</th><th>Delivery</th></tr>
  <?php foreach ($mdays as $r): $dayTotal=(int)$r['staff_n']+(int)$r['guests']; ?>
    <tr><td><?=e($r['d'])?></td><td><?=e(date('l',strtotime($r['d'])))?></td><td><?=number_format($r['tea_price'])?> RWF</td><td><?=$r['staff_n']?></td><td><?=$r['guests']?></td><td><?=$dayTotal?></td><td><?=number_format((int)$r['staff_n']*$r['tea_price'])?> RWF</td><td><?=number_format((int)$r['guests']*$r['tea_price'])?> RWF</td><td><?=e($r['srv'] ?: '-')?></td></tr>
  <?php endforeach; if (!$mdays) echo '<tr><td colspan="9">No data this month.</td></tr>'; ?>
  </table></div>
  <h2 style="margin-top:16px">Staff attendance by month</h2>
  <div class="tw"><table><tr><th>Name</th><th>Days</th><th>Cost</th></tr>
  <?php foreach ($mstaff as $r): $scq=$db->prepare('SELECT s.d FROM signs s JOIN users u ON u.id=s.user_id WHERE s.branch_id IS NULL AND substr(s.d,1,7)=? AND u.id=?'); $scq->execute([$m,$r['id']]); $personCost=0; foreach($scq->fetchAll(PDO::FETCH_COLUMN) as $sd) $personCost+=teaPriceFor($db,$sd); ?><tr><td><?=e($r['name'])?></td><td><?=$r['n']?></td><td><?=number_format($personCost)?> RWF</td></tr><?php endforeach ?>
  </table></div>
  <a class="btn alt" href="?csv=<?=e($m)?>">Download CSV</a>
</div>
<?php endif ?>

<?php elseif ($u['role'] === 'server'):
    $d=date('Y-m-d'); $s=$db->prepare('SELECT 1 FROM days WHERE d=?'); $s->execute([$d]); $done=$s->fetchColumn(); ?>
<?php if ($view === 'delivery'): ?><div class="card" id="delivery"><h2>Delivery – <?=e(date('l, d F Y'))?></h2>
<?php if (!isWork($d)): ?><p>Tea is only recorded Monday to Friday.</p>
<?php elseif ($done): ?><p class="ok">✔ You signed the delivery for today.</p>
<?php else: ?><form method="post"><input type="hidden" name="t" value="<?=e(csrf())?>"><input type="hidden" name="do" value="deliver"><button>Sign delivery for today</button></form><?php endif ?></div><?php endif ?>

<?php else:
    $selectedTeaDate = validDate($_GET['tea_date'] ?? '') ? $_GET['tea_date'] : date('Y-m-d');
    $s=$db->prepare('SELECT at FROM signs WHERE user_id=? AND d=?'); $s->execute([$u['id'],$selectedTeaDate]); $at=$s->fetchColumn();
    $s=$db->prepare('SELECT d,at FROM signs WHERE user_id=? AND branch_id IS NULL ORDER BY d DESC LIMIT 31'); $s->execute([$u['id']]); $hist=$s->fetchAll(PDO::FETCH_ASSOC); ?>
<?php if ($view === 'sign-tea'): ?><div class="card" id="sign-tea"><h2>Sign for tea</h2>
<?php if ($flash && $flashView === 'sign-tea'): ?><div class="inline-notice <?=strpos($flash,'😊')!==false?'notice-success':''?>"><?=strpos($flash,'😊')!==false?'<span class="notice-smile">😊</span>':''?><?=e($flash)?></div><?php endif ?>
<p class="note">Choose the date on which you took tea before signing. You can sign once per working day. Future dates and weekends are not accepted.</p>
<form method="post" class="formgrid">
  <input type="hidden" name="t" value="<?=e(csrf())?>"><input type="hidden" name="do" value="sign_tea">
  <div><label>Date for tea</label><input type="date" name="tea_date" value="<?=e($selectedTeaDate)?>" max="<?=e(date('Y-m-d'))?>" required></div>
  <div><?php if ($at): ?><p class="ok">✔ Signed at <?=e(date('H:i',strtotime($at)))?> for <?=e($selectedTeaDate)?>.</p>
  <?php elseif (!isWork($selectedTeaDate)): ?><p class="bad">Tea is only recorded Monday to Friday.</p>
  <?php else: ?><p>You have not signed for this date.</p><?php endif ?></div>
  <div><button <?=($at || !isWork($selectedTeaDate) || $selectedTeaDate > date('Y-m-d')) ? 'disabled' : ''?>>Sign for Tea</button></div>
</form>
<?php if ($at): ?><form method="post" onsubmit="return confirm('Remove your tea signature for this date?')"><input type="hidden" name="t" value="<?=e(csrf())?>"><input type="hidden" name="do" value="undo"><input type="hidden" name="tea_date" value="<?=e($selectedTeaDate)?>"><button class="alt">I did not take tea on this date (remove)</button></form><?php endif ?>
</div><?php endif ?>
<?php if ($view === 'signature-history'): ?>
<div class="card" id="signature-history"><h2>My last signatures</h2><div class="tw"><table><tr><th>Date</th><th>Day</th><th>Time</th></tr>
<?php foreach ($hist as $r): ?><tr><td><?=e($r['d'])?></td><td><?=e(date('l',strtotime($r['d'])))?></td><td><?=e(date('H:i',strtotime($r['at'])))?></td></tr><?php endforeach ?>
</table></div></div><?php endif ?>
<?php endif ?>
</main>
<div id="report-preview-modal" class="report-preview-modal" aria-hidden="true">
  <div class="report-preview-panel" role="dialog" aria-modal="true" aria-label="Report preview">
    <div class="report-preview-toolbar"><strong>Report preview</strong><button type="button" class="alt" onclick="closeReportPreview()">Close preview ✕</button></div>
    <iframe id="report-preview-frame" title="Tea report preview" loading="lazy"></iframe>
  </div>
</div>
<style>
.report-preview-modal{display:none;position:fixed;inset:0;z-index:9999;background:rgba(7,28,18,.72);padding:2vh 2vw;}
.report-preview-modal.open{display:flex;align-items:center;justify-content:center}
.report-preview-panel{display:flex;flex-direction:column;width:min(1200px,100%);height:96vh;background:#fff;border-radius:16px;overflow:hidden;box-shadow:0 24px 80px #0005}
.report-preview-toolbar{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:10px 16px;background:#f1f7f3;border-bottom:1px solid #d5e5da;color:#153b2b}
.report-preview-toolbar button{padding:8px 14px}
#report-preview-frame{border:0;flex:1;width:100%;background:#fff}
@media(max-width:640px){.report-preview-modal{padding:0}.report-preview-panel{height:100vh;border-radius:0}}
</style>
<script>
function openReportPreview(url){
  const modal=document.getElementById('report-preview-modal');
  const frame=document.getElementById('report-preview-frame');
  frame.src=url;
  modal.classList.add('open');
  modal.setAttribute('aria-hidden','false');
  document.body.style.overflow='hidden';
}
function closeReportPreview(){
  const modal=document.getElementById('report-preview-modal');
  modal.classList.remove('open');
  modal.setAttribute('aria-hidden','true');
  document.getElementById('report-preview-frame').src='about:blank';
  document.body.style.overflow='';
}
document.addEventListener('keydown',function(e){if(e.key==='Escape')closeReportPreview();});
</script>
</body></html>

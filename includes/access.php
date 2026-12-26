<?php
declare(strict_types=1);

require_once __DIR__ . '/error-page.php';
require_once __DIR__ . '/finance-log.php';
function access_table_exists(mysqli $conn,string $table):bool{
    $safe=$conn->real_escape_string($table);
    $r=$conn->query("SHOW TABLES LIKE '{$safe}'");
    return $r && $r->num_rows>0;
}
function is_member_user():bool{return strtolower((string)($_SESSION['role']??''))==='member';}
function current_member_id():int{
    global $conn;
    $sessionId=(int)($_SESSION['member_id']??0);
    if($sessionId>0)return $sessionId;
    $uid=(int)($_SESSION['user_id']??0);
    if($uid<=0||!isset($conn)||!($conn instanceof mysqli))return 0;
    static $cache=[]; if(isset($cache[$uid]))return $cache[$uid];
    $st=$conn->prepare('SELECT id FROM members WHERE user_id=? LIMIT 1');
    if(!$st)return 0; $st->bind_param('i',$uid);$st->execute();$row=$st->get_result()->fetch_assoc();$st->close();
    $mid=(int)($row['id']??0);$_SESSION['member_id']=$mid;return $cache[$uid]=$mid;
}
function current_user_can(string $permission):bool{
    global $conn;
    if(empty($_SESSION['user_id']))return false;
    $role=strtolower((string)($_SESSION['role']??''));
    if($role==='admin')return true;
    /* Member portal permissions are deliberately read-only and fixed. */
    if($role==='member'){
        $allowed=['dashboard.view','member.children.view','member.church.view','member.giving.view','member.projects.view','member.attendance.view','events.view','member.profile.view','member.payments.view','member.payment_gateways.view','member.programs.view','member.services.view','member.announcements.view','member.theme.view','member.harvests.view','member.notebook.manage','member.pledges.manage','member.contact.view','member.appointments.view','member.tips.view','member.worship.view'];
        return in_array($permission,$allowed,true);
    }
    // Private notes belong to the person, so leaders and staff with a member record have them too.
    if($permission==='member.notebook.manage')return current_member_id()>0;
    if(!isset($conn)||!($conn instanceof mysqli)||!access_table_exists($conn,'permissions'))return false;
    static $cache=[];$uid=(int)$_SESSION['user_id'];$key=$uid.':'.$permission;if(array_key_exists($key,$cache))return $cache[$key];
    $sql="SELECT 1 FROM permissions p LEFT JOIN role_permissions rp ON rp.permission_id=p.id AND rp.role=? LEFT JOIN user_permissions up ON up.permission_id=p.id AND up.user_id=? WHERE p.permission_key=? AND COALESCE(up.allowed,rp.allowed,0)=1 LIMIT 1";
    $st=$conn->prepare($sql);if(!$st)return $cache[$key]=false;$st->bind_param('sis',$role,$uid,$permission);$st->execute();$ok=(bool)$st->get_result()->fetch_row();$st->close();return $cache[$key]=$ok;
}
/** Administrators have full access; only they may delete users and other people's requests. */
function is_super_admin():bool{return !empty($_SESSION['user_id'])&&in_array(strtolower(trim((string)($_SESSION['role']??''))),['admin','super_admin'],true);}
function require_permission(string $permission):void{
    if(current_user_can($permission))return;
    app_error_page(403);
}
/** For addresses that only answer page scripts: stops with a JSON message unless the signed-in user has the permission. */
function require_permission_json(string $permission):void{
    if(empty($_SESSION['user_id'])){$code=401;$message='Your session has expired. Please sign in again.';}
    elseif(!empty($_SESSION['must_change_password'])){$code=403;$message='Create your own password first, then try again.';}
    elseif(!current_user_can($permission)){$code=403;$message='Your account does not have access to this.';}
    else return;
    while(ob_get_level()>0)ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode(['success'=>false,'message'=>$message]));
}
/** Staff folders and the permission that opens every page, export and save address inside them. */
const STAFF_AREAS = [
    'members' => 'members.view',
    'baptism' => 'baptism.view',
    'sunday_school' => 'sunday_school.view',
    'youth' => 'youth.view',
    'zones' => 'zones.view',
    'departments' => 'departments.view',
    'fathers_union' => 'fathers_union.view',
    'mothers_union' => 'mothers_union.view',
    'offertory' => 'offertory.view',
    'tithe' => 'tithe.view',
    'thanksgiving' => 'thanksgiving.view',
    'pledges' => 'pledges.view',
    'contributions' => 'contributions.view',
    'good_samaritan' => 'good_samaritan.view',
    'projects' => 'projects.view',
    'fundraising' => 'fundraising.view',
    'birds' => 'birds.view',
    'bulk_messages' => 'bulk_messages.view',
    'attendance' => 'attendance.view',
    'events' => 'events.view',
    'missions' => 'missions.view',
    'church_assets' => 'church_assets.view',
    'reports' => 'reports.view',
    'settings' => 'settings.manage',
    'users' => 'users.manage',
];

/**
 * The file that is really running, from the site's folder: "settings/index.php". The address typed in the browser
 * is not used for access: text added after the file name ("settings/index.php/member/prayers") would mislead it.
 */
function app_script():string{
    $root=rtrim(strtolower(str_replace('\\','/',(string)realpath(dirname(__DIR__)))),'/').'/';
    $file=strtolower(str_replace('\\','/',(string)realpath((string)($_SERVER['SCRIPT_FILENAME']??''))));
    return str_starts_with($file,$root)?substr($file,strlen($root)):basename($file);
}

/** Members open only their own pages; staff need the folder's permission. Covers addresses that load no page header. */
function enforce_area_access():void{
    $script=app_script();
    $area=str_contains($script,'/')?strtok($script,'/'):'';
    if(is_member_user()){
        if(!in_array($area,['','member','appointments','procurement'],true)&&$script!=='events/certificate.php')app_error_page(403);
        return;
    }
    if(isset(STAFF_AREAS[$area]))require_permission(STAFF_AREAS[$area]);
}

function enforce_member_read_only():void{
    if(!is_member_user())return;
    $method=strtoupper($_SERVER['REQUEST_METHOD']??'GET');
    if(in_array($method,['GET','HEAD'],true))return;
    $path='/'.app_script();
    // Procurement applies its own role/department authorization in its endpoint.
    // Assigned procurement members and department leaders need to submit and decide requests.
    if($path==='/procurement/process.php')return;
    $allowed=['/change-password.php','/member/profile.php','/member/notebook.php','/member/appointments.php','/member/daily-word.php','/member/amen.php','/member/notifications.php','/member/prayer-reminder.php','/member/testimonies.php','/member/prayer-requests.php'];
    if(in_array($path,$allowed,true))return;
    http_response_code(403);header('Content-Type: application/json; charset=utf-8');echo json_encode(['success'=>false,'message'=>'Member accounts have view-only access.']);exit;
}
function permission_for_request():string{
    $path='/'.app_script();
    if(str_starts_with($path,'/member/')){
        $map=['grow'=>'member.worship.view','testimonies'=>'member.worship.view','prayer-requests'=>'member.worship.view','daily-word'=>'member.worship.view','service-summary'=>'member.services.view','prayers'=>'member.worship.view','tips'=>'member.tips.view','hymns'=>'member.worship.view','order-of-service'=>'member.worship.view','children'=>'member.children.view','church'=>'member.church.view','giving'=>'member.giving.view','projects'=>'member.projects.view','programs'=>'member.programs.view','services'=>'member.services.view','announcements'=>'member.announcements.view','updates'=>'member.announcements.view','annual-theme'=>'member.theme.view','harvests'=>'member.harvests.view','notebook'=>'member.notebook.manage','appointments'=>'member.appointments.view','contact'=>'member.profile.view','attendance'=>'member.attendance.view','event-certificates'=>'events.view','events'=>'events.view','profile'=>'member.profile.view','payment-gateways'=>'member.payment_gateways.view','payment'=>'member.payments.view'];
        foreach($map as $n=>$p)if(str_contains($path,$n))return $p;
    }
    return STAFF_AREAS[strtok(ltrim($path,'/'),'/')]??'dashboard.view';
}
function enforce_current_page_permission():void{enforce_member_read_only();require_permission(permission_for_request());}
function member_union_status(mysqli $conn,string $table,int $memberId):bool{
    if($memberId<=0||!access_table_exists($conn,$table))return false;
    $safe=preg_replace('/[^a-z0-9_]/i','',$table);$st=$conn->prepare("SELECT 1 FROM `$safe` WHERE member_id=? AND COALESCE(status,'Active')='Active' LIMIT 1");
    if(!$st)return false;$st->bind_param('i',$memberId);$st->execute();$ok=(bool)$st->get_result()->fetch_row();$st->close();return $ok;
}

/*
 * ---------------------------------------------------------------- who may see church money
 *
 * Top leaders (finance.view_all on Users > Permissions; administrators always) see every record and total.
 * Everyone else who records collections, such as wardens, sees only the entries dated on the latest Sunday.
 * Members see no church finances, only their own pledges and their project and event contributions.
 */

/** Collection modules: folder => [table, date column]. */
const FINANCE_COLLECTIONS = [
    'offertory'      => ['offertory', 'service_date'],
    'tithe'          => ['tithe', 'tithe_date'],
    'thanksgiving'   => ['thanksgiving', 'thanksgiving_date'],
    'good_samaritan' => ['good_samaritan', 'given_on'],
    'contributions'  => ['contributions', 'contributed_on'],
];

/** Report pages open to staff who are not top leaders; every other page in reports/ is for top leaders. */
const NON_FINANCIAL_REPORTS = ['index.php', 'members_report.php', 'youth_report.php', 'attendance_report.php', 'warden_weekly.php'];

function can_view_financials(): bool
{
    global $conn;
    if (empty($_SESSION['user_id']) || is_member_user()) return false;
    $role = strtolower((string)($_SESSION['role'] ?? ''));
    if ($role === 'admin') return true;
    static $ready = null;
    if ($ready === null) {
        $ready = false;
        if (isset($conn) && $conn instanceof mysqli && access_table_exists($conn, 'permissions')) {
            $found = $conn->query("SELECT 1 FROM permissions WHERE permission_key='finance.view_all' LIMIT 1");
            $ready = $found && $found->num_rows > 0;
        }
    }
    // Until database/word_and_finance_access.sql is run, only the treasurer (and administrators) count.
    return $ready ? current_user_can('finance.view_all') : $role === 'treasurer';
}

/** The time at the church. The server's own clock may be on another timezone, which would change the day at the wrong hour. */
function church_now(): DateTimeImmutable
{
    return new DateTimeImmutable('now', new DateTimeZone('Africa/Kampala'));
}

/** The latest Sunday: today on a Sunday, otherwise the one before. */
function finance_sunday(): string
{
    $now = church_now();
    return $now->modify('-' . $now->format('w') . ' days')->format('Y-m-d');
}

/** The only date this user may see collections for, or null when they may see everything. */
function finance_scope_date(): ?string
{
    return can_view_financials() ? null : finance_sunday();
}

/** Notice for collection pages limited to one Sunday; '' for top leaders. */
function finance_scope_notice(): string
{
    $date = finance_scope_date();
    if ($date === null) return '';
    return '<div class="alert alert-info finance-scope-notice"><span><i class="fas fa-circle-info"></i> Showing Sunday '
        . date('j F Y', strtotime($date)) . ' only. Entries you save with another date are kept, but only church leaders can see them.</span></div>';
}

/**
 * Stops staff who are not top leaders from opening a collection entry of another date than the latest Sunday.
 * $orLater also allows the days since then, for pledge payments, which come in on any day.
 */
function finance_require_sunday(string $table, string $dateColumn, int $id, bool $orLater = false): void
{
    global $conn;
    $sunday = $id > 0 ? finance_scope_date() : null;
    if ($sunday === null) return;
    $result = $conn->query("SELECT 1 FROM `$table` WHERE id=$id AND DATE(`$dateColumn`)" . ($orLater ? '>=' : '=') . "'$sunday' LIMIT 1");
    if (!$result || $result->num_rows === 0) deny_access('You can only open entries ' . ($orLater ? 'since ' : 'for ') . 'Sunday ' . date('j F Y', strtotime($sunday)) . '.');
}

function deny_access(string $message): never
{
    app_error_page(403, $message);
}

/**
 * Called by requireLogin(), so it also covers the endpoints and receipts that do not load the page header.
 * Uses the script that is really running, not the address typed in the browser.
 */
function enforce_finance_access(): void
{
    global $conn;
    $script = app_script();
    $file = basename($script);
    $dir = basename(dirname($script));
    $leadersOnly = 'Only church leaders with access to the finances can open this.';

    if (isset(FINANCE_COLLECTIONS[$dir])) {
        require_permission($dir . '.view');
        $sunday = finance_scope_date();
        if ($sunday === null) return;
        if ($file === 'download_member_receipts.php') deny_access($leadersOnly);
        [$table, $dateColumn] = FINANCE_COLLECTIONS[$dir];
        foreach ([$_GET, $_POST] as $input) {
            foreach (['id', 'tithe_id'] as $key) finance_require_sunday($table, $dateColumn, (int)($input[$key] ?? 0));
        }
    } elseif ($dir === 'expenses') {
        if (!can_view_financials()) deny_access($leadersOnly);
        if ($_SERVER['REQUEST_METHOD'] === 'GET') finance_log_viewed($conn, $script);
    } elseif ($dir === 'reports') {
        require_permission('reports.view');
        if (!in_array($file, NON_FINANCIAL_REPORTS, true)) {
            if (!can_view_financials()) deny_access($leadersOnly);
            if ($file !== 'finance_log.php') finance_log_viewed($conn, $script);
        }
    } elseif ($dir === 'pledges') {
        require_permission('pledges.view');
        if ($file === 'statistics.php') {
            if (!can_view_financials()) deny_access($leadersOnly);
            finance_log_viewed($conn, $script);
        }
    } elseif ($dir === 'fundraising') {
        require_permission('fundraising.view');
        if ($file === 'download_receipt.php') finance_require_sunday('fundraising_collections', 'collection_date', (int)($_GET['id'] ?? 0));
    }
}

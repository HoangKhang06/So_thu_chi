<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
const APP_VERSION = '1.0.0';
$cats=['income'=>['salary'=>'Lương','gift'=>'Quà tặng','other'=>'Thu khác'],
       'expense'=>['food'=>'Ăn uống','travel'=>'Đi lại','study'=>'Học tập','home'=>'Nhà ở','other'=>'Khác']];
function fetchRow(PDO $db,string $sql,array $params): array|false {
    $q=$db->prepare($sql);$q->execute($params);return $q->fetch();
}
function stop(int $status,string $message): never {http_response_code($status);exit(e($message));}
function param(array $source,string $key): string {return is_string($source[$key]??null) ? $source[$key] : '';}
function csrf(): string {return '<input type="hidden" name="csrf" value="'.e($_SESSION['csrf']).'">';}
function money(mixed $n): string {return number_format((int)$n,0,',','.').' đ';}
function moneyPlain(mixed $n): string {return number_format((int)$n,0,',','.');}

$month=param($_GET,'month') ?: date('Y-m');
if (!preg_match('/\A20\d{2}-(0[1-9]|1[0-2])\z/',$month)) stop(400,'Tháng không hợp lệ.');
$next=(new DateTimeImmutable($month.'-01'))->modify('+1 month')->format('Y-m-d');
$uid=(int)($_SESSION['uid']??0);
$error='';

$tab=param($_GET,'tab') ?: 'overview';
if (!in_array($tab,['overview','transactions','add','report'],true)) $tab='overview';

if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!hash_equals($_SESSION['csrf'],param($_POST,'csrf'))) stop(403,'Phiên biểu mẫu không hợp lệ.');
    $action=param($_POST,'action');
    if ($action==='login' && !$uid) {
        if (time() < (int)($_SESSION['retry_at']??0)) stop(429,'Vui lòng đợi trước khi thử lại.');
        $email=strtolower(trim(param($_POST,'email')));$pw=param($_POST,'password');
        $user=strlen($email)<=254 ? fetchRow($db,'SELECT id,password_hash FROM users WHERE email=?',[$email]) : false;
        $valid=strlen($pw)<=72 && password_verify($pw,$user['password_hash']??'$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi');
        if ($user && $valid) {
            if (!session_regenerate_id(true)) stop(503,'Không thể tạo phiên đăng nhập.');
            $_SESSION=['uid'=>(int)$user['id'],'csrf'=>bin2hex(random_bytes(32))];
            redirect();
        }
        $_SESSION['retry_at']=time()+3;
        $error='Email hoặc mật khẩu không đúng.';
    } elseif (!$uid) {
        stop(401,'Cần đăng nhập.');
    } elseif ($action==='logout') {
        $_SESSION=[];session_destroy();
        $c=session_get_cookie_params();
        setcookie(session_name(),'', ['expires'=>time()-3600,'path'=>$c['path'],'secure'=>$c['secure'],'httponly'=>true,'samesite'=>'Lax']);
        redirect();
    } elseif ($action==='delete' || $action==='save') {
        $raw=param($_POST,'id');
        $id=$raw==='' ? 0 : filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($id===false || ($action==='delete' && !$id)) stop(400,'Mã giao dịch không hợp lệ.');
        if ($id && !fetchRow($db,'SELECT id FROM entries WHERE id=? AND user_id=?',[$id,$uid])) stop(404,'Không tìm thấy giao dịch.');
        if ($action==='delete') {
            $db->prepare('DELETE FROM entries WHERE id=? AND user_id=?')->execute([$id,$uid]);
            header('Location: index.php?month='.$month.'&tab=transactions',true,303);exit;
        }
        $kind=param($_POST,'kind');$category=param($_POST,'category');$date=param($_POST,'date');
        $amount=param($_POST,'amount');$note=trim(param($_POST,'note'));
        $d=preg_match('/\A20\d{2}-\d{2}-\d{2}\z/',$date) ? DateTimeImmutable::createFromFormat('!Y-m-d',$date) : false;
        if (!isset($cats[$kind][$category]) || !$d || $d->format('Y-m-d')!==$date ||
            !preg_match('/\A[1-9][0-9]{0,12}\z/',$amount) || (int)$amount>1000000000000 || strlen($note)>500) {
            http_response_code(422);$error='Kiểm tra ngày, danh mục và số tiền nguyên dương (tối đa 1.000 tỷ đ). Ghi chú tối đa 500 byte.';
            $tab='add';
        } else {
            $v=[$kind,(int)$amount,$category,$date,$note];
            if ($id) $db->prepare('UPDATE entries SET kind=?,amount=?,category=?,occurred_on=?,note=? WHERE id=? AND user_id=?')->execute([...$v,$id,$uid]);
            else $db->prepare('INSERT INTO entries(kind,amount,category,occurred_on,note,user_id) VALUES (?,?,?,?,?,?)')->execute([...$v,$uid]);
            header('Location: index.php?month='.substr($date,0,7).'&tab=transactions',true,303);exit;
        }
    } else stop(400,'Thao tác không hợp lệ.');
}

$edit=false;$rows=[];$total=['income'=>0,'expense'=>0];$breakdown=[];$userEmail='TÀI KHOẢN DEMO';
if ($uid) {
    $uRow=fetchRow($db,'SELECT email FROM users WHERE id=?',[$uid]);
    if ($uRow && !empty($uRow['email'])) $userEmail=strtoupper($uRow['email']);
    if (isset($_GET['edit'])) {
        $id=filter_var(param($_GET,'edit'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$id || !($edit=fetchRow($db,'SELECT * FROM entries WHERE id=? AND user_id=?',[$id,$uid]))) stop(404,'Không tìm thấy giao dịch.');
        $tab='add';
    }
    $bounds=[$uid,$month.'-01',$next];
    $q=$db->prepare('SELECT kind,category,SUM(amount) AS subtotal FROM entries WHERE user_id=? AND occurred_on>=? AND occurred_on<? GROUP BY kind,category');
    $q->execute($bounds);
    foreach($q as $item){$total[$item['kind']]+=(int)$item['subtotal'];if($item['kind']==='expense')$breakdown[$item['category']]=(int)$item['subtotal'];}
    $page=filter_var(param($_GET,'page'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100000]]) ?: 1;
    $offset=($page-1)*25;
    $q=$db->prepare('SELECT * FROM entries WHERE user_id=? AND occurred_on>=? AND occurred_on<? ORDER BY occurred_on DESC,id DESC LIMIT 26 OFFSET '.$offset);
    $q->execute($bounds);$rows=$q->fetchAll();
}

$labels=['expense'=>'Chi','income'=>'Thu'];
$chartColors=['#1d63dc','#129454','#f59e0b','#a855f7','#ef4444'];
$donutStops=[];
if ($total['expense']>0) {
    $acc=0;$ci=0;
    foreach($breakdown as $catCode=>$amt) {
        $pct=($amt/$total['expense'])*100;
        $c=$chartColors[$ci % count($chartColors)];
        $donutStops[]=$c.' '.round($acc,2).'% '.round($acc+$pct,2).'%';
        $acc+=$pct;$ci++;
    }
}
$donutBg=$donutStops ? 'conic-gradient('.implode(', ',$donutStops).')' : '#e2e8f0';
$monthLabel=substr($month,5,2).'/'.substr($month,0,4);
?>
<!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>SO THU CHI</title>
<link rel="stylesheet" href="style.css">
</head>
<body>

<header class="topbar">
    <div class="brand">SO THU CHI</div>
    <div class="account-badge"><?=e($uid ? $userEmail : 'TÀI KHOẢN DEMO')?></div>
</header>

<?php if(!$uid): ?>
<main class="login-wrapper">
    <section class="login-card">
        <h2>Đăng nhập</h2>
        <?php if($error): ?><p class="error" role="alert"><?=e($error)?></p><?php endif; ?>
        <form method="post">
            <?=csrf()?>
            <label>Email
                <input type="email" name="email" maxlength="254" placeholder="demo@example.com" required autocomplete="username">
            </label>
            <label>Mật khẩu
                <input type="password" name="password" maxlength="72" placeholder="••••••••••••" required autocomplete="current-password">
            </label>
            <button class="btn-primary btn-block" name="action" value="login">ĐĂNG NHẬP</button>
        </form>
        <p class="login-hint">Ứng dụng quản lý thu chi hằng ngày trên AWS</p>
    </section>
</main>

<?php else: ?>
<div class="app-shell">
    <aside class="sidebar">
        <nav class="side-nav">
            <a href="?month=<?=e($month)?>&amp;tab=overview" class="nav-item <?=$tab==='overview'?'active':''?>">Tổng quan</a>
            <a href="?month=<?=e($month)?>&amp;tab=transactions" class="nav-item <?=$tab==='transactions'?'active':''?>">Giao dịch</a>
            <a href="?month=<?=e($month)?>&amp;tab=add" class="nav-item <?=$tab==='add'?'active':''?>">Thêm giao dịch</a>
            <a href="?month=<?=e($month)?>&amp;tab=report" class="nav-item <?=$tab==='report'?'active':''?>">Báo cáo tháng</a>
            <form method="post" class="logout-form">
                <?=csrf()?>
                <button type="submit" name="action" value="logout" class="nav-item nav-logout">Đăng xuất</button>
            </form>
        </nav>
    </aside>

    <main class="content-area">
        <?php if($error): ?><p class="error" role="alert"><?=e($error)?></p><?php endif; ?>

        <?php if($tab==='overview'): ?>
        <div class="page-head">
            <h1>Tổng quan thu chi</h1>
            <form class="month-picker" method="get">
                <input type="hidden" name="tab" value="overview">
                <input type="month" name="month" value="<?=e($month)?>" required>
                <button type="submit" class="btn-outline">Xem</button>
            </form>
        </div>

        <div class="kpi-grid">
            <div class="kpi-card">
                <span class="kpi-label">Tổng thu</span>
                <strong class="kpi-value text-green"><?=money($total['income'])?></strong>
            </div>
            <div class="kpi-card">
                <span class="kpi-label">Tổng chi</span>
                <strong class="kpi-value text-red"><?=money($total['expense'])?></strong>
            </div>
            <div class="kpi-card">
                <span class="kpi-label">Chênh lệch</span>
                <strong class="kpi-value text-blue"><?=money($total['income']-$total['expense'])?></strong>
            </div>
        </div>

        <div class="overview-bottom">
            <section class="panel-card">
                <h2>Chi tiêu theo danh mục</h2>
                <div class="donut-box">
                    <div class="donut-ring" style="background: <?=e($donutBg)?>;">
                        <div class="donut-hole">CHI</div>
                    </div>
                    <?php if($breakdown): ?>
                    <ul class="legend-list">
                        <?php $ci=0; foreach($breakdown as $catCode=>$amt): $c=$chartColors[$ci % count($chartColors)]; $ci++; ?>
                        <li><span class="dot" style="background:<?=$c?>"></span><?=e($cats['expense'][$catCode]??$catCode)?>: <strong><?=money($amt)?></strong></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php else: ?>
                    <p class="muted-note">Chưa có khoản chi trong tháng <?=e($monthLabel)?>.</p>
                    <?php endif; ?>
                </div>
            </section>

            <section class="panel-card">
                <h2>Giao dịch gần đây</h2>
                <div class="recent-list">
                    <?php foreach(array_slice($rows,0,5) as $r): ?>
                    <div class="recent-row">
                        <span class="recent-cat"><?=e($cats[$r['kind']][$r['category']]??$r['category'])?></span>
                        <strong class="<?=$r['kind']==='income'?'text-green':'text-red'?>">
                            <?=($r['kind']==='income'?'':'-').money($r['amount'])?>
                        </strong>
                    </div>
                    <?php endforeach; ?>
                    <?php if(!$rows): ?>
                    <p class="muted-note">Chưa có giao dịch nào trong tháng này.</p>
                    <?php endif; ?>
                </div>
            </section>
        </div>

        <?php elseif($tab==='add'): ?>
        <div class="page-head">
            <h1><?=$edit ? 'Chỉnh sửa giao dịch' : 'Thêm giao dịch'?></h1>
        </div>

        
        <section class="panel-card form-panel">
            <form method="post" class="horiz-form">
                <?=csrf()?>
                <input type="hidden" name="id" value="<?=e($edit['id']??'')?>">

                <div class="form-row">
                    <label for="date">Ngày giao dịch</label>
                    <input id="date" type="date" name="date" required
                        value="<?=e($edit['occurred_on']??date('Y-m-d'))?>">
                </div>

                <div class="form-row">
                    <label for="kind">Loại giao dịch</label>
                    <select name="kind" id="kind">
                        <?php foreach($labels as $k=>$label): ?>
                        <option value="<?=$k?>" <?=($edit['kind']??'expense')===$k?'selected':''?>>
                            <?=$label?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-row">
                    <label for="category">Danh mục</label>
                    <select name="category" id="category">
                        <?php foreach($cats as $k=>$group): foreach($group as $code=>$label): ?>
                        <option data-kind="<?=$k?>" value="<?=$code?>"
                            <?=($edit['kind']??'expense')===$k && ($edit['category']??'food')===$code?'selected':''?>>
                            <?=e($label)?>
                        </option>
                        <?php endforeach; endforeach; ?>
                    </select>
                </div>

                <div class="form-row">
                    <label for="amount">Số tiền (VNĐ)</label>
                    <input id="amount" type="number" name="amount"
                        min="1" max="1000000000000" step="1"
                        placeholder="120000" required
                        value="<?=e($edit['amount']??'')?>">
                </div>

                <div class="form-row">
                    <label for="note">Ghi chú</label>
                    <input id="note" type="text" name="note"
                        maxlength="500" placeholder="Nhập ghi chú..."
                        value="<?=e($edit['note']??'')?>">
                </div>

                <div class="form-row">
                    <label></label>
                    <div class="form-actions">
                        <button type="submit" name="action" value="save" class="btn-primary">
                            LƯU GIAO DỊCH
                        </button>

                        <?php if($edit): ?>
                        <a href="?month=<?=e($month)?>&amp;tab=transactions" class="btn-outline">
                            Hủy
                        </a>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </section>


        <?php elseif($tab==='transactions'): ?>
        <div class="page-head">
            <h1>Danh sách giao dịch</h1>
            <form class="month-picker" method="get">
                <input type="hidden" name="tab" value="transactions">
                <input type="month" name="month" value="<?=e($month)?>" required>
                <button type="submit" class="btn-outline">Lọc</button>
            </form>
        </div>

        <section class="panel-card table-panel">
            <table class="tx-table">
                <thead>
                    <tr>
                        <th>Ngày</th>
                        <th>Loại</th>
                        <th>Danh mục</th>
                        <th>Số tiền</th>
                        <th>Ghi chú</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach(array_slice($rows,0,25) as $r): ?>
                    <tr>
                        <td><?=e(date('d/m/Y',strtotime($r['occurred_on'])))?></td>
                        <td class="<?=$r['kind']==='income'?'text-green':'text-red'?>"><?=$r['kind']==='income'?'Thu':'Chi'?></td>
                        <td><?=e($cats[$r['kind']][$r['category']]??$r['category'])?></td>
                        <td><?=moneyPlain($r['amount'])?></td>
                        <td><?=e($r['note'])?></td>
                        <td class="action-cell">
                            <details class="row-menu">
                                <summary aria-label="Thao tác">•••</summary>
                                <div class="menu-pop">
                                    <a href="?month=<?=e($month)?>&amp;tab=add&amp;edit=<?=$r['id']?>">Sửa</a>
                                    <form method="post" class="delete">
                                        <?=csrf()?>
                                        <input type="hidden" name="id" value="<?=$r['id']?>">
                                        <button type="submit" name="action" value="delete" class="btn-del">Xóa</button>
                                    </form>
                                </div>
                            </details>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if(!$rows): ?>
                    <tr><td colspan="6" class="empty-cell">Chưa có giao dịch nào trong tháng <?=e($monthLabel)?>.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <?php if($page>1 || count($rows)>25): ?>
            <div class="pagination">
                <?php if($page>1): ?><a href="?month=<?=e($month)?>&amp;tab=transactions&amp;page=<?=$page-1?>">← Trang trước</a><?php endif; ?>
                <span>Trang <?=$page?></span>
                <?php if(count($rows)>25): ?><a href="?month=<?=e($month)?>&amp;tab=transactions&amp;page=<?=$page+1?>">Trang sau →</a><?php endif; ?>
            </div>
            <?php endif; ?>
        </section>

        <?php elseif($tab==='report'): ?>
        <div class="page-head">
            <h1>Báo cáo theo tháng</h1>
            <form class="month-picker" method="get">
                <input type="hidden" name="tab" value="report">
                <input type="month" name="month" value="<?=e($month)?>" required>
                <button type="submit" class="btn-outline">Xem</button>
            </form>
        </div>

        <section class="panel-card report-panel">
            <h2>Tháng <?=e($monthLabel)?> - Tổng chi theo danh mục</h2>
            <?php $maxExpense = $breakdown ? max($breakdown) : 1; ?>
            <div class="bar-chart-wrap">
                <div class="bar-columns">
                    <?php $ci=0; foreach($cats['expense'] as $code=>$label):
                        $val=$breakdown[$code]??0;
                        $heightPct=$val>0 ? max(12,round(($val/$maxExpense)*100)) : 4;
                        $c=$chartColors[$ci % count($chartColors)];$ci++;
                    ?>
                    <div class="bar-col">
                        <span class="bar-val"><?=$val>0 ? moneyPlain($val) : '0'?></span>
                        <div class="bar-rect" style="height: <?=$heightPct?>%; background: <?=$val>0 ? $c : '#e2e8f0'?>;"></div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <div class="bar-axis"></div>
                <div class="bar-labels">
                    <?php foreach($cats['expense'] as $code=>$label): ?>
                    <span><?=e($label)?></span>
                    <?php endforeach; ?>
                </div>
            </div>
            <p class="report-note">Tổng thu: <strong class="text-green"><?=money($total['income'])?></strong> · Tổng chi: <strong class="text-red"><?=money($total['expense'])?></strong> · Chênh lệch: <strong class="text-blue"><?=money($total['income']-$total['expense'])?></strong></p>
        </section>
        <?php endif; ?>

        <footer class="app-footer">Phiên bản <?=APP_VERSION?> · Máy phục vụ: <?=e(gethostname())?></footer>
    </main>
</div>
<?php endif; ?>

<script src="app.js" defer></script>
</body>
</html>
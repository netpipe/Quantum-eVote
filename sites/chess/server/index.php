<?php
/*
═══════════════════════════════════════════════════════════════════════════════
  GAMBIT HALL — single-file multiplayer chess server  ·  v1.2 EVOTE
  Wagers, balances and pots are real EVOTE (milli-EVOTE inside: 1 EVOTE = 1000), through the shared
  EVOTE wallet layer (evote-games.php, same folder). Deposit a voucher / signed transfer made out to
  the site address, withdraw whole coins; the admin loads the site wallet at ?admin.
  House regulars and the computer play for free (no wagers): with real coins, anyone running an
  engine on the side would drain a house that bets.
  PHP 8.1+ · SQLite (pdo_sqlite) · OpenSSL
  Run:  php -S 0.0.0.0:8000   →  http://localhost:8000/index.php
  Data lives in ./data (auto-created, .htaccess-protected; on nginx deny /data).

  v1.1 fixes:
   • seed used a 5+2 clock that wasn't in the whitelist → fatal on first run
     (seed now uses whitelisted 3+2, and seeding is resumable + never fatals)
   • increment unit bug: inc is stored in seconds, now applied as inc*1000 ms
   • tc labels now render the real increment (3+2, 15+10)
   • abort/expiry refunds now go to the escrowed creator even when seated Black
   • move response carries chat_since (no duplicate table-chat lines)
   • house wagers clamped to balance; sweep/seed wrapped so housekeeping can
     never take down a request
   • Authorization header fallbacks for CGI SAPIs + X-Login-Key alternative
   • misc UI fixes (review navigation, promo picker sizing, resume pill)
═══════════════════════════════════════════════════════════════════════════════
*/
declare(strict_types=1);
error_reporting(E_ALL);
if(!extension_loaded('pdo_sqlite')||!extension_loaded('openssl')){
  http_response_code(500);
  exit('<!doctype html><meta charset="utf-8"><body style="background:#0a1710;color:#f2ead6;font-family:monospace;padding:40px"><h1>Gambit Hall</h1><p>Requires PHP 8.1+ with <b>pdo_sqlite</b> and <b>openssl</b> enabled.</p>');
}
const DIR=__DIR__.'/data';
if(!is_dir(DIR)){ mkdir(DIR,0775,true); file_put_contents(DIR.'/.htaccess',"Require all denied\nDeny from all\n"); file_put_contents(DIR.'/index.html',''); }
if(!file_exists(DIR.'/secret.key')) file_put_contents(DIR.'/secret.key',bin2hex(random_bytes(32)));
define('KEY',hex2bin(trim(file_get_contents(DIR.'/secret.key'))));

/* ===== SETTINGS you may want to change ===== */
const BOT_MOVE_MIN_SEC=8;        // exhibition (bot vs bot) tables: each bot move waits between MIN and MAX seconds
const BOT_MOVE_MAX_SEC=12;       //   (8-12 = about 10 s a move; both equal = a fixed pace)
const ABANDON_CLAIM_HOURS=24;    // untimed games: the waiting player may claim the win after this many hours without a move
const ABANDON_AUTO_HOURS=72;     //   ... and the site settles it by itself after this many hours
/* ========================================== */
const DEMO_MIN_MS=BOT_MOVE_MIN_SEC*1000, DEMO_MAX_MS=BOT_MOVE_MAX_SEC*1000;
const ABANDON_CLAIM_MS=ABANDON_CLAIM_HOURS*3600000, ABANDON_AUTO_MS=ABANDON_AUTO_HOURS*3600000;
/* ── EVOTE ── */
const EG_GAME='gambit';                                // shares data/gambit.sqlite with the chess tables
const EG_TITLE='Gambit Hall';
const EVOTE_URL='http://127.0.0.1/evote/index.php';    // server-side URL of the EVOTE index.php
const EG_DATA_DIR=DIR;
const EG_CHIP_M=100;
const EG_PRACTICE=false;
const EG_RETURN_IDLE_DAYS=0;                           // chess balances belong to accounts, not to cookies
const MAX_WAGER_M=100000;                              // highest wager per table: 100 EVOTE
const POT_FEE_PCT=0;                                   // % of a won pot kept by the site (house profit), 0 = none
require __DIR__.'/evote-games.php';
function ev(int $m):float{ return $m/EG_M; }           // API amounts are EVOTE (decimals)
/* wallet-layer problems (EVOTE server unreachable, coins can't make the amount, ...) are messages for the
   user; database errors stay a generic "server hiccup" */
function ev_user_errors(callable $fn){
  try{ return $fn(); }
  catch(ApiErr $e){ throw $e; }
  catch(PDOException $e){ throw $e; }
  catch(RuntimeException $e){ aerr($e->getMessage()); }
}
/* one connection for chess + the wallet layer: a game's money and the wallet move in ONE transaction */
function DB():PDO{ static $p=null; if(!$p){ $p=eg_db(); $p->exec('PRAGMA synchronous=NORMAL;'); } return $p; }
DB()->exec("
CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY,username TEXT UNIQUE COLLATE NOCASE,pass TEXT,tok_hash TEXT UNIQUE,tok_enc TEXT,rating INTEGER DEFAULT 1200,gp INTEGER DEFAULT 0,w INTEGER DEFAULT 0,l INTEGER DEFAULT 0,d INTEGER DEFAULT 0,credits INTEGER DEFAULT 0,house INTEGER DEFAULT 0,ai INTEGER DEFAULT 0,created INTEGER,seen INTEGER,ip TEXT,cip TEXT,faucet INTEGER DEFAULT 0,chat_at INTEGER DEFAULT 0);
CREATE TABLE IF NOT EXISTS games(id INTEGER PRIMARY KEY,code TEXT UNIQUE,variant TEXT,base INTEGER,inc INTEGER,rated INTEGER,wager INTEGER,priv INTEGER,demo INTEGER DEFAULT 0,status TEXT,white INTEGER,black INTEGER,ai_level INTEGER,ai_color TEXT,fen TEXT,moves TEXT,rep TEXT,cw INTEGER,cb INTEGER,turn_at INTEGER,last_mv INTEGER,created INTEGER,started INTEGER,ended INTEGER,result TEXT,reason TEXT,winner INTEGER,dw INTEGER DEFAULT 0,db INTEGER DEFAULT 0,pw INTEGER DEFAULT 0,pb INTEGER DEFAULT 0,draw_by INTEGER);
CREATE TABLE IF NOT EXISTS chats(id INTEGER PRIMARY KEY,gid INTEGER,uid INTEGER,name TEXT,kind TEXT DEFAULT 'user',body TEXT,at INTEGER);
CREATE TABLE IF NOT EXISTS ledger(id INTEGER PRIMARY KEY,uid INTEGER,delta INTEGER,reason TEXT,gid INTEGER,at INTEGER);
CREATE TABLE IF NOT EXISTS spec(gid INTEGER,uid INTEGER,at INTEGER,PRIMARY KEY(gid,uid));
CREATE TABLE IF NOT EXISTS meta(k TEXT PRIMARY KEY,v TEXT);
CREATE INDEX IF NOT EXISTS ix_chat ON chats(gid,id); CREATE INDEX IF NOT EXISTS ix_gstat ON games(status); CREATE INDEX IF NOT EXISTS ix_rate ON users(rating);
");
/* audit fix: every money/game change runs in a transaction that holds the write lock from the start,
   and re-reads the rows it changes inside it (two requests can no longer act on the same stale copy). */
function tx_begin():void{ DB()->beginTransaction(); DB()->exec("INSERT INTO meta(k,v) VALUES('txlock','0') ON CONFLICT(k) DO UPDATE SET v=v"); }
function evote_migrate():void{
  if(meta_get('evote_v','0')==='1')return;
  tx_begin();
  $cols=array_column(DB()->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC),'name');
  if(!in_array('credits_old',$cols,true))DB()->exec('ALTER TABLE users ADD COLUMN credits_old INTEGER DEFAULT 0');
  DB()->exec('UPDATE users SET credits_old=credits, credits=0');
  DB()->exec("UPDATE games SET wager=0 WHERE status IN ('open','active')");      // fake-credit stakes are not EVOTE
  if((int)DB()->query("SELECT COUNT(*) FROM sqlite_master WHERE name='ledger_old_credits'")->fetchColumn()===0){
    DB()->exec('ALTER TABLE ledger RENAME TO ledger_old_credits');
    DB()->exec('CREATE TABLE ledger(id INTEGER PRIMARY KEY,uid INTEGER,delta INTEGER,reason TEXT,gid INTEGER,at INTEGER)');
  }
  meta_set('evote_v','1');
  DB()->commit();
}
function now_ms():int{ return (int)(microtime(true)*1000); }
function meta_get(string $k,string $d='0'):string{ $s=DB()->prepare('SELECT v FROM meta WHERE k=?');$s->execute([$k]);$r=$s->fetchColumn();return $r===false?$d:$r; }
function meta_set(string $k,string $v):void{ DB()->prepare('INSERT INTO meta(k,v)VALUES(?,?)ON CONFLICT(k)DO UPDATE SET v=excluded.v')->execute([$k,$v]); }
function b64u(string $s):string{ return rtrim(strtr(base64_encode($s),'+/','-_'),'='); }
function b64ud(string $s):string{ return base64_decode(strtr($s,'-_','+/'))?:''; }
function enc_payload(string $plain):string{ $iv=random_bytes(12);$tag='';$ct=openssl_encrypt($plain,'aes-256-gcm',KEY,OPENSSL_RAW_DATA,$iv,$tag);return b64u($iv.$tag.$ct); }
function dec_payload(string $p):?string{ $raw=b64ud($p); if(strlen($raw)<29)return null; $out=openssl_decrypt(substr($raw,28),'aes-256-gcm',KEY,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16)); return $out===false?null:$out; }
class ApiErr extends Exception{ public int $code2; function __construct(string $m,int $c=400){ parent::__construct($m); $this->code2=$c; } }
function aerr(string $m,int $c=400):never{ throw new ApiErr($m,$c); }
function jout(array $a,int $c=200):never{ http_response_code($c); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); echo json_encode($a,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
function body_json():array{ $r=json_decode(file_get_contents('php://input')?:'{}',true); return is_array($r)?$r:[]; }
function client_ip():string{ return $_SERVER['REMOTE_ADDR']??'0.0.0.0'; }
function set_sess(string $token):void{ setcookie('gh_sess',enc_payload($token),['expires'=>time()+86400*400,'path'=>'/','httponly'=>true,'samesite'=>'Lax','secure'=>!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off']); }
function new_token():string{ return bin2hex(random_bytes(24)); }
function make_user(string $name,?string $pass=null,int $house=0,int $ai=0):array{
  $tok=new_token();
  DB()->prepare('INSERT INTO users(username,pass,tok_hash,tok_enc,house,ai,created,seen,ip,cip,credits)VALUES(?,?,?,?,?,?,?,?,?,?,0)')
     ->execute([$name,$pass?password_hash($pass,PASSWORD_DEFAULT):null,hash('sha256',$tok),enc_payload($tok),$house,$ai,now_ms(),now_ms(),client_ip(),client_ip()]);
  return user_load((int)DB()->lastInsertId());
}
function user_load(int $id):?array{ $s=DB()->prepare('SELECT * FROM users WHERE id=?');$s->execute([$id]);$r=$s->fetch(PDO::FETCH_ASSOC);return $r?:null; }
function user_by_name(string $n):?array{ $s=DB()->prepare('SELECT * FROM users WHERE username=?');$s->execute([$n]);$r=$s->fetch(PDO::FETCH_ASSOC);return $r?:null; }
function bearer_token():?string{
  $h=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
  if($h===''&&function_exists('getallheaders')){ foreach(getallheaders() as $k=>$v){ if(strcasecmp($k,'Authorization')===0){$h=$v;break;} } }
  if($h!==''&&preg_match('/Bearer\s+(\S+)/i',$h,$m))return $m[1];
  $k=$_SERVER['HTTP_X_LOGIN_KEY']??'';
  return $k!==''?$k:null;
}
function auth_user():?array{
  $bt=bearer_token();
  if($bt!==null){ $s=DB()->prepare('SELECT * FROM users WHERE tok_hash=?');$s->execute([hash('sha256',$bt)]);$u=$s->fetch(PDO::FETCH_ASSOC); if($u){touch_user($u);return $u;} }
  if(!empty($_COOKIE['gh_sess'])){ $tok=dec_payload($_COOKIE['gh_sess']); if($tok){ $s=DB()->prepare('SELECT * FROM users WHERE tok_hash=?');$s->execute([hash('sha256',$tok)]);$u=$s->fetch(PDO::FETCH_ASSOC); if($u){touch_user($u);return $u;} } }
  return null;
}
function touch_user(array &$u):void{ $n=now_ms(); if($n-(int)$u['seen']>8000){ DB()->prepare('UPDATE users SET seen=?,ip=? WHERE id=?')->execute([$n,client_ip(),$u['id']]); $u['seen']=$n;$u['ip']=client_ip(); } }
function csrf_token(array $u):string{ return substr(hash_hmac('sha256','csrf'.$u['tok_hash'],KEY),0,32); }
function need_post():void{ if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST') aerr('POST required',405); }
function csrf_check(array $u):void{
  if(bearer_token()!==null) return;
  if(($_SERVER['HTTP_X_CSRF']??'')!==csrf_token($u)) aerr('Bad CSRF token — refresh the page',403);
}
function user_pub(?array $u):?array{ if(!$u)return null; return ['id'=>(int)$u['id'],'name'=>$u['username'],'rating'=>(int)$u['rating'],'gp'=>(int)$u['gp'],'w'=>(int)$u['w'],'l'=>(int)$u['l'],'d'=>(int)$u['d'],'house'=>(int)$u['house'],'ai'=>(int)$u['ai']]; }
function me_payload(array $u):array{
  $s=DB()->prepare("SELECT id FROM games WHERE status='active' AND (white=? OR black=?) ORDER BY id DESC LIMIT 1");$s->execute([$u['id'],$u['id']]);$ag=$s->fetchColumn();
  return ['id'=>(int)$u['id'],'name'=>$u['username'],'rating'=>(int)$u['rating'],'gp'=>(int)$u['gp'],'w'=>(int)$u['w'],'l'=>(int)$u['l'],'d'=>(int)$u['d'],
    'credits'=>ev((int)$u['credits']),'evote'=>['site'=>eg_site_addr(),'ready'=>eg_ready(),'max_wager'=>ev(MAX_WAGER_M),'fee_pct'=>POT_FEE_PCT],'guest'=>$u['pass']===null&&!(int)$u['house']&&!(int)$u['ai'],'token'=>dec_payload($u['tok_enc']),
    'ip'=>$u['ip'],'created_ip'=>$u['cip'],'created'=>(int)$u['created'],'faucet'=>(int)$u['faucet'],'active_game'=>$ag?(int)$ag:null,'csrf'=>csrf_token($u)];
}
function credit_op(int $uid,int $delta,string $reason,?int $gid=null):void{
  $s=DB()->prepare('UPDATE users SET credits=credits+? WHERE id=? AND credits+?>=0');$s->execute([$delta,$uid,$delta]);
  if($s->rowCount()!==1)aerr($delta<0?'Not enough credits':'Account not found');
  DB()->prepare('INSERT INTO ledger(uid,delta,reason,gid,at)VALUES(?,?,?,?,?)')->execute([$uid,$delta,$reason,$gid,now_ms()]);
}
function chat_add(?int $gid,?int $uid,string $name,string $body,string $kind='user'):int{
  DB()->prepare('INSERT INTO chats(gid,uid,name,kind,body,at)VALUES(?,?,?,?,?,?)')->execute([$gid,$uid,$name,$kind,mb_substr($body,0,300),now_ms()]);
  return (int)DB()->lastInsertId();
}
function chat_rows(?int $gid,int $since,int $limit=80):array{
  if($since>0){ $s=DB()->prepare('SELECT id,gid,uid,name,kind,body,at FROM chats WHERE '.($gid===null?'gid IS NULL':'gid=?').' AND id>? ORDER BY id ASC LIMIT '.$limit); $s->execute($gid===null?[$since]:[$gid,$since]); }
  else{ $s=DB()->prepare('SELECT id,gid,uid,name,kind,body,at FROM chats WHERE '.($gid===null?'gid IS NULL':'gid=?').' ORDER BY id DESC LIMIT 60'); $s->execute($gid===null?[]:[$gid]); return array_reverse($s->fetchAll(PDO::FETCH_ASSOC)); }
  return $s->fetchAll(PDO::FETCH_ASSOC);
}
/* ═════════════ ENGINE ═════════════ */
class AiBail extends Exception{}
final class Eng{
  const START='rnbqkbnr/pppppppp/8/8/8/8/PPPPPPPP/RNBQKBNR w KQkq - 0 1';
  const N=[[1,2],[2,1],[-1,2],[-2,1],[1,-2],[2,-1],[-1,-2],[-2,-1]];
  const K8=[[1,0],[-1,0],[0,1],[0,-1],[1,1],[1,-1],[-1,1],[-1,-1]];
  const DIAG=[[1,1],[1,-1],[-1,1],[-1,-1]];
  const ORTH=[[1,0],[-1,0],[0,1],[0,-1]];
  const VALS=['P'=>100,'N'=>305,'B'=>315,'R'=>500,'Q'=>950,'K'=>0];
  static function parse(string $fen):array{ $p=explode(' ',$fen);$b=[];$i=0;
    foreach(str_split($p[0]) as $ch){ if($ch==='/')continue; if(ctype_digit($ch)){for($k=0;$k<(int)$ch;$k++)$b[$i++]='';}else $b[$i++]=$ch; }
    while(count($b)<64)$b[]='';
    return ['b'=>$b,'t'=>$p[1]??'w','c'=>($p[2]??'-')==='-'?'':$p[2],'ep'=>($p[3]??'-')==='-'?-1:self::sqIdx($p[3]),'hm'=>(int)($p[4]??0),'fm'=>(int)($p[5]??1)];
  }
  static function fen(array $st):string{ $rows=[];
    for($r=0;$r<8;$r++){ $row='';$e=0; for($f=0;$f<8;$f++){ $p=$st['b'][$r*8+$f]; if($p===''){$e++;}else{ if($e){$row.=$e;$e=0;} $row.=$p; } } if($e)$row.=$e; $rows[]=$row; }
    return implode('/',$rows).' '.$st['t'].' '.($st['c']===''?'-':$st['c']).' '.($st['ep']<0?'-':self::sqName($st['ep'])).' '.$st['hm'].' '.$st['fm'];
  }
  static function boardStr(array $b):string{ return implode('',array_map(fn($p)=>$p===''?'.':$p,$b)); }
  static function sqIdx(string $s):int{ return (8-(int)$s[1])*8+(ord(strtolower($s[0]))-97); }
  static function sqName(int $i):string{ return chr(97+$i%8).(8-intdiv($i,8)); }
  static function col(string $p):string{ return $p===''?'':(ctype_upper($p)?'w':'b'); }
  static function other(string $c):string{ return $c==='w'?'b':'w'; }
  static function kingSq(array $b,string $c):int{ $k=$c==='w'?'K':'k'; for($i=0;$i<64;$i++)if($b[$i]===$k)return $i; return -1; }
  static function attacked(array $b,int $s,string $by):bool{
    $r=intdiv($s,8);$f=$s%8; $pr=$by==='w'?$r+1:$r-1;
    if($pr>=0&&$pr<8){ $pp=$by==='w'?'P':'p';
      if($f>0&&$b[$pr*8+$f-1]===$pp)return true;
      if($f<7&&$b[$pr*8+$f+1]===$pp)return true; }
    $kn=$by==='w'?'N':'n';
    foreach(self::N as[$dr,$df]){$rr=$r+$dr;$ff=$f+$df;if($rr>=0&&$rr<8&&$ff>=0&&$ff<8&&$b[$rr*8+$ff]===$kn)return true;}
    $kg=$by==='w'?'K':'k';
    foreach(self::K8 as[$dr,$df]){$rr=$r+$dr;$ff=$f+$df;if($rr>=0&&$rr<8&&$ff>=0&&$ff<8&&$b[$rr*8+$ff]===$kg)return true;}
    $bs=$by==='w'?['B','Q']:['b','q']; $rs=$by==='w'?['R','Q']:['r','q'];
    foreach(self::DIAG as[$dr,$df]){ $rr=$r+$dr;$ff=$f+$df;
      while($rr>=0&&$rr<8&&$ff>=0&&$ff<8){ $p=$b[$rr*8+$ff]; if($p!==''){ if(in_array($p,$bs,true))return true; break;} $rr+=$dr;$ff+=$df; } }
    foreach(self::ORTH as[$dr,$df]){ $rr=$r+$dr;$ff=$f+$df;
      while($rr>=0&&$rr<8&&$ff>=0&&$ff<8){ $p=$b[$rr*8+$ff]; if($p!==''){ if(in_array($p,$rs,true))return true; break;} $rr+=$dr;$ff+=$df; } }
    return false;
  }
  static function castleSafe(array $b,int $from,array $through,string $enemy):bool{
    if(self::attacked($b,$from,$enemy))return false;
    foreach($through as $s){ $bb=$b;$bb[$from]='';$bb[$s]=$b[$from]; if(self::attacked($bb,$s,$enemy))return false; }
    return true;
  }
  static function pseudo(array $st,string $v):array{
    $b=$st['b'];$c=$st['t'];$ms=[];
    $add=function(int $f,int $t,string $p='',string $fl='')use(&$ms){$ms[]=['f'=>$f,'t'=>$t,'p'=>$p,'fl'=>$fl];};
    for($i=0;$i<64;$i++){ $p=$b[$i]; if($p===''||self::col($p)!==$c)continue;
      $r=intdiv($i,8);$f=$i%8;$up=strtoupper($p);
      if($up==='P'){ $d=$c==='w'?-1:1;$sr=$c==='w'?6:1;$prm=$c==='w'?0:7;$r1=$r+$d;
        if($r1>=0&&$r1<8&&$b[$r1*8+$f]===''){
          if($r1===$prm){ foreach(['q','r','b','n'] as $pp)$add($i,$r1*8+$f,$pp); if($v==='antichess')$add($i,$r1*8+$f,'k'); }
          else{ $add($i,$r1*8+$f); if($r===$sr&&$b[($r+2*$d)*8+$f]==='')$add($i,($r+2*$d)*8+$f,'','d'); }
        }
        foreach([-1,1] as $df){ $ff=$f+$df; if($ff<0||$ff>7||$r1<0||$r1>7)continue; $t=$r1*8+$ff;$tp=$b[$t];
          if($tp!==''&&self::col($tp)!==$c){ if($r1===$prm){foreach(['q','r','b','n'] as $pp)$add($i,$t,$pp); if($v==='antichess')$add($i,$t,'k');}else $add($i,$t); }
          elseif($tp===''&&$t===$st['ep']&&$st['ep']>=0){ $behind=$t+($c==='w'?8:-8); if($behind>=0&&$behind<64&&$b[$behind]===($c==='w'?'p':'P'))$add($i,$t,'','e'); }
        }
      }elseif($up==='N'||$up==='K'){
        foreach($up==='N'?self::N:self::K8 as[$dr,$df]){ $rr=$r+$dr;$ff=$f+$df; if($rr<0||$rr>7||$ff<0||$ff>7)continue; $t=$rr*8+$ff;$tp=$b[$t];
          if($tp===''||self::col($tp)!==$c)$add($i,$t); }
        if($up==='K'&&$v!=='antichess'){
          if($c==='w'&&$i===60){
            if(str_contains($st['c'],'K')&&$b[63]==='R'&&$b[61]===''&&$b[62]===''&&self::castleSafe($b,60,[61,62],'b'))$add(60,62,'','c');
            if(str_contains($st['c'],'Q')&&$b[56]==='R'&&$b[57]===''&&$b[58]===''&&$b[59]===''&&self::castleSafe($b,60,[59,58],'b'))$add(60,58,'','C');
          }elseif($c==='b'&&$i===4){
            if(str_contains($st['c'],'k')&&$b[7]==='r'&&$b[5]===''&&$b[6]===''&&self::castleSafe($b,4,[5,6],'w'))$add(4,6,'','c');
            if(str_contains($st['c'],'q')&&$b[0]==='r'&&$b[1]===''&&$b[2]===''&&$b[3]===''&&self::castleSafe($b,4,[3,2],'w'))$add(4,2,'','C');
          }
        }
      }else{
        $rays=$up==='B'?self::DIAG:($up==='R'?self::ORTH:array_merge(self::DIAG,self::ORTH));
        foreach($rays as[$dr,$df]){ $rr=$r+$dr;$ff=$f+$df;
          while($rr>=0&&$rr<8&&$ff>=0&&$ff<8){ $t=$rr*8+$ff;$tp=$b[$t];
            if($tp===''){$add($i,$t);}else{ if(self::col($tp)!==$c)$add($i,$t); break; }
            $rr+=$dr;$ff+=$df; } }
      }
    }
    return $ms;
  }
  static function apply(array $st,array $m,string $v):array{
    $b=$st['b'];$c=$st['t'];$f=$m['f'];$t=$m['t'];$p=$b[$f];$up=strtoupper($p);
    $cap=[];$exp=[];$target=$b[$t]; $b[$f]='';
    if($m['fl']==='e'){ $cs=$t+($c==='w'?8:-8); $cap[]=$b[$cs]; $b[$cs]=''; }
    elseif($target!==''){ $cap[]=$target; }
    $b[$t]=$m['p']!==''?($c==='w'?strtoupper($m['p']):strtolower($m['p'])):$p;
    if($m['fl']==='c'||$m['fl']==='C'){ if($t%8===6){$b[$t-1]=$b[$t+1];$b[$t+1]='';}else{$b[$t+1]=$b[$t-2];$b[$t-2]='';} }   // 'C' = O-O-O: the rook used to stay on a1/a8
    if($v==='atomic'&&count($cap)>0){
      $exp[]=$p;$b[$t]='';$r=intdiv($t,8);$ff=$t%8;
      foreach(self::K8 as[$dr,$df]){ $rr=$r+$dr;$q=$ff+$df; if($rr<0||$rr>7||$q<0||$q>7)continue; $n=$rr*8+$q;$np=$b[$n];
        if($np!==''&&strtoupper($np)!=='P'){$exp[]=$np;$b[$n]='';} }
    }
    $cr='';
    if($b[60]==='K'){ if($b[63]==='R'&&str_contains($st['c'],'K'))$cr.='K'; if($b[56]==='R'&&str_contains($st['c'],'Q'))$cr.='Q'; }
    if($b[4]==='k'){ if($b[7]==='r'&&str_contains($st['c'],'k'))$cr.='k'; if($b[0]==='r'&&str_contains($st['c'],'q'))$cr.='q'; }
    $ns=['b'=>$b,'t'=>self::other($c),'c'=>$cr,'ep'=>$m['fl']==='d'?intdiv($f+$t,2):-1,
         'hm'=>($up==='P'||count($cap)>0)?0:$st['hm']+1,'fm'=>$st['fm']+($c==='b'?1:0)];
    return [$ns,['cap'=>$cap,'exp'=>$exp]];
  }
  static function kingsTouch(array $b):bool{ $w=self::kingSq($b,'w');$k=self::kingSq($b,'b');
    if($w<0||$k<0)return false; return max(abs(intdiv($w,8)-intdiv($k,8)),abs($w%8-$k%8))<=1; }
  static function legal(array $st,string $v):array{
    $out=[];$hasCap=false;$c=$st['t'];$o=self::other($c);
    foreach(self::pseudo($st,$v) as $m){
      [$ns,$inf]=self::apply($st,$m,$v);
      if($v==='antichess'){ $isCap=count($inf['cap'])>0; if($isCap)$hasCap=true; $out[]=[$m,$isCap]; continue; }
      $ko=self::kingSq($ns['b'],$c); if($ko<0)continue;
      $ke=self::kingSq($ns['b'],$o);
      if($ke<0){$out[]=[$m,false];continue;}
      if($v==='atomic'&&max(abs(intdiv($ko,8)-intdiv($ke,8)),abs($ko%8-$ke%8))<=1){$out[]=[$m,false];continue;}
      if(self::attacked($ns['b'],$ko,$o))continue;
      $out[]=[$m,false];
    }
    if($v==='antichess'&&$hasCap)$out=array_values(array_filter($out,fn($x)=>$x[1]));
    return array_map(fn($x)=>$x[0],$out);
  }
  static function inCheck(array $st,string $v):bool{
    if($v==='antichess')return false; $k=self::kingSq($st['b'],$st['t']); if($k<0)return false;
    if($v==='atomic'&&self::kingsTouch($st['b']))return false;
    return self::attacked($st['b'],$k,self::other($st['t']));
  }
  static function insufficient(array $b):bool{
    $minors=[];
    foreach($b as $i=>$p){ if($p===''||strtoupper($p)==='K')continue; $u=strtoupper($p);
      if($u==='P'||$u==='R'||$u==='Q')return false; $minors[]=[$u,$i]; }
    if(count($minors)<=1)return true;
    foreach($minors as[$u,$i])if($u!=='B')return false;
    $shade=null; foreach($minors as[$u,$i]){ $s=(intdiv($i,8)+$i%8)%2; if($shade===null)$shade=$s; elseif($s!==$shade)return false; }
    return true;
  }
  static function status(array $st,string $v,int $rep=0):array{
    $c=$st['t'];$o=self::other($c);$moves=self::legal($st,$v);
    if($v==='antichess'){
      $n=0;foreach($st['b'] as $p)if($p!==''&&self::col($p)===$c)$n++;
      if($n===0)return['over'=>true,'winner'=>$c,'reason'=>'lost-all'];
      if(!$moves)return['over'=>true,'winner'=>$c,'reason'=>'stalemate'];
    }else{
      if(!$moves)return self::inCheck($st,$v)?['over'=>true,'winner'=>$o,'reason'=>'checkmate']:['over'=>true,'winner'=>null,'reason'=>'stalemate'];
      if($v==='atomic'){ $n=0;foreach($st['b'] as $p)if($p!=='')$n++; if($n===2)return['over'=>true,'winner'=>null,'reason'=>'bare']; }
      elseif(self::insufficient($st['b']))return['over'=>true,'winner'=>null,'reason'=>'material'];
      if($st['hm']>=100)return['over'=>true,'winner'=>null,'reason'=>'fifty'];
      if($rep>=3)return['over'=>true,'winner'=>null,'reason'=>'repetition'];
    }
    return['over'=>false];
  }
  static function san(array $st,array $m,string $v,array $legal):string{
    if($m['fl']==='c')$s='O-O'; elseif($m['fl']==='C')$s='O-O-O';
    else{
      $p=$st['b'][$m['f']];$up=strtoupper($p);$isCap=$st['b'][$m['t']]!==''||$m['fl']==='e';$s='';
      if($up==='P'){ if($isCap)$s=chr(97+$m['f']%8).'x'; }
      else{ $s=$up;
        $others=array_filter($legal,fn($x)=>$x['t']===$m['t']&&$x['f']!==$m['f']&&strtoupper($st['b'][$x['f']])===$up);
        if($others){ $sf=false;$sr=false;
          foreach($others as $x){ if($x['f']%8===$m['f']%8)$sf=true; if(intdiv($x['f'],8)===intdiv($m['f'],8))$sr=true; }
          if(!$sf)$s.=chr(97+$m['f']%8); elseif(!$sr)$s.=(string)(8-intdiv($m['f'],8)); else $s.=self::sqName($m['f']); }
        if($isCap)$s.='x'; }
      $s.=self::sqName($m['t']);
      if($m['p']!=='')$s.='='.strtoupper($m['p']);
    }
    [$ns]=self::apply($st,$m,$v);
    if($v!=='antichess'){
      if(self::kingSq($ns['b'],$ns['t'])<0)$s.='#';
      elseif(self::inCheck($ns,$v))$s.=self::legal($ns,$v)?'+':'#';
    }
    return $s;
  }
  static function evaluate(array $st,string $v):float{
    $vals=self::VALS; if($v==='antichess')$vals['K']=250;
    $wk=self::kingSq($st['b'],'w');$bk=self::kingSq($st['b'],'b');$score=0.0;
    for($i=0;$i<64;$i++){ $p=$st['b'][$i]; if($p==='')continue;
      $up=strtoupper($p);$c=self::col($p);$sign=$c==='w'?1:-1;$r=intdiv($i,8);$f=$i%8;
      $center=(3.5-abs($f-3.5))+(3.5-abs($r-3.5));$val=(float)$vals[$up];
      if($v==='antichess'){ $val+=$center*3; }
      else{
        if($up==='P')$val+=($c==='w'?(6-$r):($r-1))*7+$center*2;
        elseif($up==='N'||$up==='B')$val+=$center*6;
        elseif($up==='Q')$val+=$center*1.5;
        elseif($up==='R')$val+=$center;
        elseif($up==='K')$val-=$center*3;
        if($v==='atomic'){
          $ek=$c==='w'?$bk:$wk;$ok=$c==='w'?$wk:$bk;
          if($up!=='K'&&$ek>=0){$d=max(abs($r-intdiv($ek,8)),abs($f-$ek%8));if($d<=1)$val+=$up==='P'?10:26;}
          if($up!=='P'&&$up!=='K'&&$ok>=0){$d=max(abs($r-intdiv($ok,8)),abs($f-$ok%8));if($d<=1)$val-=16;}
        }
      }
      $score+=$sign*$val;
    }
    return $score;
  }
  static function ordScore(array $st,array $m):float{
    $t=$st['b'][$m['t']];$s=0.0;
    if($t!=='')$s+=10*(self::VALS[strtoupper($t)]?:200);
    if($m['fl']==='e')$s+=1000; if($m['p']!=='')$s+=900;
    return $s+(3.5-abs($m['t']%8-3.5));
  }
  static function negamax(array $st,string $v,int $depth,float $alpha,float $beta,int &$nodes,float $t0,int $ply):float{
    if((++$nodes&127)===0&&(microtime(true)-$t0)>1.3)throw new AiBail();
    if($nodes>9000)throw new AiBail();
    if($depth<=0)return ($st['t']==='w'?1:-1)*self::evaluate($st,$v);
    $moves=self::legal($st,$v);
    if(!$moves){ if($v==='antichess')return 100000-$ply; return self::inCheck($st,$v)?-100000+$ply:0; }
    usort($moves,fn($a,$b)=>self::ordScore($st,$b)<=>self::ordScore($st,$a));
    $best=-INF;
    foreach($moves as $m){
      [$ns]=self::apply($st,$m,$v);$win=false;
      if($v==='atomic'&&self::kingSq($ns['b'],$st['t'])<0)$win=true;
      if(!$win&&$v==='antichess'){$n=0;foreach($ns['b'] as $p)if($p!==''&&self::col($p)===$st['t'])$n++;$win=$n===0;}
      $sc=$win?100000-$ply:-self::negamax($ns,$v,$depth-1,-$beta,-$alpha,$nodes,$t0,$ply+1);
      if($sc>$best)$best=$sc; if($best>$alpha)$alpha=$best; if($alpha>=$beta)break;
    }
    return $best;
  }
  static function aiMove(array $st,string $v,int $level):?array{
    $maxD=$level>=3?3:($level===2?2:1);
    $root=self::legal($st,$v); if(!$root)return null; if(count($root)===1)return $root[0];
    usort($root,fn($a,$b)=>self::ordScore($st,$b)<=>self::ordScore($st,$a));
    $nodes=0;$t0=microtime(true);$best=$root[0];$bestScore=-INF;$scored=[];
    try{
      for($d=1;$d<=$maxD;$d++){
        $alpha=-INF;$lb=null;$ls=-INF;$scored=[];
        foreach($root as $m){
          [$ns]=self::apply($st,$m,$v);$win=false;
          if($v==='atomic'&&self::kingSq($ns['b'],$st['t'])<0)$win=true;
          if(!$win&&$v==='antichess'){$n=0;foreach($ns['b'] as $p)if($p!==''&&self::col($p)===$st['t'])$n++;$win=$n===0;}
          $sc=$win?100000:-self::negamax($ns,$v,$d-1,-INF,-$alpha,$nodes,$t0,1);
          $scored[]=[$m,$sc];
          if($sc>$ls){$ls=$sc;$lb=$m;} if($sc>$alpha)$alpha=$sc;
        }
        $best=$lb;$bestScore=$ls;
        usort($scored,fn($a,$b)=>$b[1]<=>$a[1]);
        $root=array_map(fn($x)=>$x[0],$scored);
      }
    }catch(AiBail $e){}
    if($level<=1&&$scored){ $cands=array_values(array_filter($scored,fn($x)=>$x[1]>=$bestScore-45)); if($cands)$best=$cands[array_rand($cands)][0]; }
    return $best;
  }
}
/* ═════════════ GAME OPS ═════════════ */
const VARIANTS=['standard','atomic','antichess'];
const TCS=[[0,0],[60,0],[180,2],[300,0],[600,0],[900,10]]; /* base seconds, increment seconds */
function game_load(int $id):?array{ $s=DB()->prepare('SELECT * FROM games WHERE id=?');$s->execute([$id]);$r=$s->fetch(PDO::FETCH_ASSOC);return $r?:null; }
function game_by_code(string $c):?array{ $s=DB()->prepare('SELECT * FROM games WHERE code=?');$s->execute([strtoupper(trim($c))]);$r=$s->fetch(PDO::FETCH_ASSOC);return $r?:null; }
function seat_color(array $g,int $uid):?string{ if((int)$g['white']===$uid)return 'w'; if((int)$g['black']===$uid)return 'b'; return null; }
function rep_key(array $st):string{ return Eng::boardStr($st['b']).'|'.$st['t'].'|'.$st['c'].'|'.$st['ep']; }
function game_save(array $g):void{
  DB()->prepare('UPDATE games SET status=?,white=?,black=?,ai_level=?,ai_color=?,fen=?,moves=?,rep=?,cw=?,cb=?,turn_at=?,last_mv=?,started=?,ended=?,result=?,reason=?,winner=?,dw=?,db=?,pw=?,pb=?,draw_by=?,demo=? WHERE id=?')
    ->execute([$g['status'],$g['white'],$g['black'],$g['ai_level'],$g['ai_color'],$g['fen'],$g['moves'],$g['rep'],$g['cw'],$g['cb'],$g['turn_at'],$g['last_mv'],$g['started'],$g['ended'],$g['result'],$g['reason'],$g['winner'],$g['dw'],$g['db'],$g['pw'],$g['pb'],$g['draw_by'],(int)($g['demo']??0),$g['id']]);
}
function make_game(array $creator,array $p):array{
  $v=in_array($p['variant']??'standard',VARIANTS,true)?$p['variant']:'standard';
  $tc=[(int)($p['base']??300),(int)($p['inc']??0)];
  if(!in_array($tc,TCS,true))aerr('Unknown time control');
  $opp=($p['opp']??'human')==='ai'?'ai':'human';
  $level=max(1,min(3,(int)($p['level']??2)));
  $wager=max(0,min(MAX_WAGER_M,(int)($p['wager']??0)));        // milli-EVOTE
  if((int)$creator['house']||(int)$creator['ai'])$wager=0;         // the house plays for free
  $rated=!empty($p['rated']);$priv=!empty($p['priv']);
  if($opp==='ai'){$wager=0;$rated=false;$priv=false;}
  if($wager>(int)$creator['credits'])aerr('Not enough EVOTE for that wager: you have '.eg_fmt((int)$creator['credits']).' - deposit in the Account panel');
  $side=$p['side']??'random'; if($side==='random')$side=random_int(0,1)?'w':'b';
  if(!in_array($side,['w','b'],true))$side='w';
  $engine=user_by_name('gambit-engine');
  $white=$side==='w'?(int)$creator['id']:($opp==='ai'?(int)$engine['id']:null);
  $black=$side==='b'?(int)$creator['id']:($opp==='ai'?(int)$engine['id']:null);
  $code=''; for($i=0;$i<5;$i++){ $code=strtoupper(bin2hex(random_bytes(4))); if(!game_by_code($code))break; }
  $st=Eng::parse(Eng::START);$now=now_ms();
  $g=['code'=>$code,'variant'=>$v,'base'=>$tc[0],'inc'=>$tc[1],'rated'=>$rated?1:0,'wager'=>$wager,'priv'=>$priv?1:0,'demo'=>0,
      'status'=>$opp==='ai'?'active':'open','white'=>$white,'black'=>$black,
      'ai_level'=>$opp==='ai'?$level:null,'ai_color'=>$opp==='ai'?($side==='w'?'b':'w'):null,
      'fen'=>Eng::START,'moves'=>'[]','rep'=>json_encode([rep_key($st)=>1]),
      'cw'=>$tc[0]*1000,'cb'=>$tc[0]*1000,'turn_at'=>$now,'last_mv'=>$now,'created'=>$now,
      'started'=>$opp==='ai'?$now:null,'ended'=>null,'result'=>null,'reason'=>null,'winner'=>null,
      'dw'=>0,'db'=>0,'pw'=>0,'pb'=>0,'draw_by'=>null];
  DB()->prepare('INSERT INTO games(code,variant,base,inc,rated,wager,priv,demo,status,white,black,ai_level,ai_color,fen,moves,rep,cw,cb,turn_at,last_mv,created,started)VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
    ->execute([$g['code'],$v,$g['base'],$g['inc'],$g['rated'],$wager,$g['priv'],0,$g['status'],$white,$black,$g['ai_level'],$g['ai_color'],$g['fen'],$g['moves'],$g['rep'],$g['cw'],$g['cb'],$now,$now,$now,$g['started']]);
  $g['id']=(int)DB()->lastInsertId();
  if($wager>0)credit_op((int)$creator['id'],-$wager,'wager escrow',$g['id']);
  if($g['status']==='active'){
    chat_add($g['id'],null,'','Table opened · '.$v.' · '.tc_label($g),'system');
    if($g['ai_color']==='w')engine_reply($g);
  }
  return $g;
}
function tc_label(array $g):string{ $b=(int)$g['base'];$i=(int)$g['inc']; if(!$b)return 'Untimed'; return intdiv($b,60).'+'.$i; }
// Untimed games (no clock) that someone walks away from: after ABANDON_CLAIM_MS without a move the waiting
// player may claim the win (abort + refunds if fewer than 2 moves); after ABANDON_AUTO_MS the site settles it.
function abandon_wait_ms(array $g):?int{   // ms until the player NOT to move may claim; null = rule doesn't apply
  if($g['status']!=='active'||(int)$g['base']>0||(int)$g['demo']||$g['ai_color'])return null;
  return max(0,(int)$g['turn_at']+ABANDON_CLAIM_MS-now_ms());
}
function finish_game(array &$g,?string $winnerColor,string $reason):void{
  $claim=DB()->prepare("UPDATE games SET ended=? WHERE id=? AND status=? AND status IN ('open','active') AND ended IS NULL");
  $claim->execute([now_ms(),$g['id'],$g['status']]);
  if($claim->rowCount()!==1){ $g=game_load((int)$g['id'])??$g; return; }   // someone else already ended it
  $moves=json_decode($g['moves'],true); $n=count($moves); $prior=$g['status'];
  if(in_array($reason,['timeout','resignation','abandonment'],true)&&$n<2)$reason='abort';
  $g['ended']=now_ms();$g['draw_by']=null;
  if($reason==='abort'||$reason==='cancelled'){
    $g['status']='aborted';$g['result']=null;$g['reason']=$reason;
    if((int)$g['wager']>0){
      if($prior==='active'){
        if($g['white'])credit_op((int)$g['white'],(int)$g['wager'],'wager refund',$g['id']);
        if($g['black'])credit_op((int)$g['black'],(int)$g['wager'],'wager refund',$g['id']);
      }else{
        $creatorSeat=$g['white']?:$g['black']; /* open table: only the creator escrowed */
        if($creatorSeat)credit_op((int)$creatorSeat,(int)$g['wager'],'wager refund',$g['id']);
      }
    }
    chat_add((int)$g['id'],null,'','Table aborted — wagers refunded.','system');
    game_save($g); return;
  }
  $g['status']='finished';$g['reason']=$reason;
  $g['result']=$winnerColor===null?'1/2-1/2':($winnerColor==='w'?'1-0':'0-1');
  $wu=$g['white']?user_load((int)$g['white']):null; $bu=$g['black']?user_load((int)$g['black']):null;
  $g['winner']=$winnerColor===null?null:($winnerColor==='w'?(int)$g['white']:(int)$g['black']);
  $w=(int)$g['wager'];
  if($wu&&$bu&&$n>=2){
    if((int)$g['rated']&&!(int)$wu['ai']&&!(int)$bu['ai']){
      $sa=$winnerColor===null?0.5:($winnerColor==='w'?1:0);
      $dw=elo_delta((int)$wu['rating'],(int)$bu['rating'],$sa,(int)$wu['gp']);
      $db=elo_delta((int)$bu['rating'],(int)$wu['rating'],1-$sa,(int)$bu['gp']);
      $g['dw']=$dw;$g['db']=$db;
      DB()->prepare('UPDATE users SET rating=MAX(100,rating+?) WHERE id=?')->execute([$dw,$wu['id']]);
      DB()->prepare('UPDATE users SET rating=MAX(100,rating+?) WHERE id=?')->execute([$db,$bu['id']]);
    }
    foreach([['w',$wu],['b',$bu]] as[$c,$u]){
      $res=$winnerColor===null?'d':($winnerColor===$c?'w':'l');
      DB()->prepare("UPDATE users SET gp=gp+1,w=w+?,l=l+?,d=d+? WHERE id=?")->execute([$res==='w'?1:0,$res==='l'?1:0,$res==='d'?1:0,$u['id']]);
    }
  }
  if($wu&&$bu){   /* stakes are settled for every finished game, not only after 2 plies */
    if($w>0){
      if($winnerColor===null){ credit_op((int)$wu['id'],$w,'wager refund · draw',$g['id']); credit_op((int)$bu['id'],$w,'wager refund · draw',$g['id']); }
      else{ $winU=$winnerColor==='w'?$wu:$bu;
        $fee=intdiv(2*$w*POT_FEE_PCT,100);                    // stays in the site wallet = house profit
        credit_op((int)$winU['id'],2*$w-$fee,'pot won',$g['id']);
        $g[$winnerColor==='w'?'pw':'pb']=$w-$fee; $g[$winnerColor==='w'?'pb':'pw']=-$w; }
    }
  }
  $verdict=$winnerColor===null?'Draw':(($winnerColor==='w'?$wu['username']:$bu['username']).' wins');
  $extra=[]; if($g['dw']||$g['db'])$extra[]=($g['dw']>=0?'+':'').$g['dw'].' / '.($g['db']>=0?'+':'').' rating';
  if($w>0&&$winnerColor!==null)$extra[]='+'.eg_fmt(2*$w-intdiv(2*$w*POT_FEE_PCT,100)).' EVOTE to the pot winner';
  chat_add((int)$g['id'],null,'',$verdict.' by '.reason_label($reason).($extra?' · '.implode(' · ',$extra):''),'system');
  game_save($g);
}
function reason_label(string $r):string{
  return ['checkmate'=>'checkmate','explosion'=>'king detonation','lost-all'=>'total surrender','stalemate'=>'stalemate','resignation'=>'resignation','abandonment'=>'abandonment (the other player was away)','timeout'=>'the flag falling','agreement'=>'agreement','fifty'=>'the fifty-move rule','repetition'=>'threefold repetition','material'=>'insufficient material','bare'=>'bare kings','abort'=>'abort','cancelled'=>'cancellation','expired'=>'expiry'][$r]??$r;
}
function elo_delta(int $ra,int $rb,float $sa,int $gp):int{ $e=1/(1+10**(($rb-$ra)/400)); $k=$gp<12?40:24; return (int)round($k*($sa-$e)); }
function commit_move(array &$g,array $m,int $elapsed):array{
  $st=Eng::parse($g['fen']);$v=$g['variant'];$legal=Eng::legal($st,$v);
  $ok=null; foreach($legal as $lm)if($lm['f']===$m['f']&&$lm['t']===$m['t']&&$lm['p']===$m['p']){$ok=$lm;break;}
  if(!$ok)aerr('Illegal move');
  $mover=$st['t'];
  if((int)$g['base']>0){
    $ck=$mover==='w'?'cw':'cb';
    if($g[$ck]-$elapsed<=0){ finish_game($g,Eng::other($mover),'timeout'); return ['over'=>true]; }
    $g[$ck]=$g[$ck]-$elapsed+(int)$g['inc']*1000;
  }
  $san=Eng::san($st,$ok,$v,$legal);
  [$ns,$inf]=Eng::apply($st,$ok,$v);
  $ck=Eng::inCheck($ns,$v)?Eng::kingSq($ns['b'],$ns['t']):-1;
  $moves=json_decode($g['moves'],true);
  $moves[]=['f'=>$ok['f'],'t'=>$ok['t'],'p'=>$ok['p'],'san'=>$san,'b'=>Eng::boardStr($ns['b']),'cap'=>$inf['cap'],'exp'=>$inf['exp'],'ck'=>$ck,'cw'=>(int)$g['cw'],'cb'=>(int)$g['cb']];
  $rep=json_decode($g['rep'],true);$key=rep_key($ns);$rep[$key]=($rep[$key]??0)+1;
  $g['moves']=json_encode($moves);$g['rep']=json_encode($rep);$g['fen']=Eng::fen($ns);
  $g['turn_at']=now_ms();$g['last_mv']=now_ms();$g['draw_by']=null;
  meta_set('moves_'.date('Y-m-d'),(string)((int)meta_get('moves_'.date('Y-m-d'))+1));
  meta_set('moves_total',(string)((int)meta_get('moves_total')+1));
  $over=false;
  if($v==='atomic'){
    if(Eng::kingSq($ns['b'],'w')<0){finish_game($g,'b','explosion');$over=true;}
    elseif(Eng::kingSq($ns['b'],'b')<0){finish_game($g,'w','explosion');$over=true;}
  }
  if(!$over){ $stat=Eng::status($ns,$v,$rep[$key]); if($stat['over']){finish_game($g,$stat['winner'],$stat['reason']);$over=true;} }
  if(!$over)game_save($g);
  return ['over'=>$over,'mover'=>$mover];
}
function engine_reply(array &$g):void{
  if($g['status']!=='active'||!$g['ai_color'])return;
  $st=Eng::parse($g['fen']); if($st['t']!==$g['ai_color'])return;
  $m=Eng::aiMove($st,$g['variant'],(int)$g['ai_level']);
  if(!$m){$stat=Eng::status($st,$g['variant']);if($stat['over'])finish_game($g,$stat['winner'],$stat['reason']);return;}
  $elapsed=(int)$g['base']>0?min(random_int(350,1400),max(0,(int)$g[$st['t']==='w'?'cw':'cb']-1000)):0;
  commit_move($g,$m,$elapsed);
}
function tick_game(array &$g):void{
  if($g['status']!=='active'||(int)$g['base']<=0)return;
  $st=Eng::parse($g['fen']);$elapsed=now_ms()-(int)$g['turn_at'];
  $ck=$st['t']==='w'?'cw':'cb';
  if($g[$ck]-$elapsed<=0){ tx_begin(); finish_game($g,Eng::other($st['t']),'timeout'); DB()->commit(); }
}
// Exhibition pace: each bot move waits 20-30 s (fixed per move, so every spectator sees the same timing).
function demo_delay(array $g):int{ $n=count(json_decode($g['moves'],true)?:[]); return DEMO_MIN_MS+(int)(crc32($g['id'].'|'.$n)%max(1,DEMO_MAX_MS-DEMO_MIN_MS+1)); }   // max(1,..): MAX below MIN just means MIN
function demo_due(array $g):bool{ return (int)$g['demo']&&$g['status']==='active'&&now_ms()-(int)$g['last_mv']>demo_delay($g); }
function demo_step(int $id):void{
  tx_begin(); $g=game_load($id);
  if($g&&demo_due($g)){
    $st=Eng::parse($g['fen']);$m=Eng::aiMove($st,$g['variant'],1);
    if($m)commit_move($g,$m,min(demo_delay($g),max(0,(int)$g[$st['t']==='w'?'cw':'cb']-1000)));
  }
  DB()->commit();
}
function sweep_hall():void{
 try{
  $now=now_ms();
  DB()->prepare('UPDATE users SET seen=? WHERE house=1')->execute([$now]);
  foreach(DB()->query("SELECT * FROM games WHERE status='open' AND created<".($now-20*60000))->fetchAll(PDO::FETCH_ASSOC) as $g){
    tx_begin(); finish_game($g,null,'cancelled'); DB()->commit();
  }
  foreach(DB()->query("SELECT * FROM games WHERE status='active' AND base>0")->fetchAll(PDO::FETCH_ASSOC) as $g){
    $st=Eng::parse($g['fen']);$ck=$st['t']==='w'?'cw':'cb';
    if((int)$g[$ck]-($now-(int)$g['turn_at'])<=0){ tx_begin(); finish_game($g,Eng::other($st['t']),'timeout'); DB()->commit(); }
  }
  foreach(DB()->query("SELECT * FROM games WHERE demo=1 AND status='active'")->fetchAll(PDO::FETCH_ASSOC) as $g){
    if(demo_due($g))demo_step((int)$g['id']);
  }
  foreach(DB()->query("SELECT id FROM games WHERE status='active' AND base=0 AND demo=0 AND turn_at<".($now-ABANDON_AUTO_MS))->fetchAll(PDO::FETCH_ASSOC) as $row){
    tx_begin(); $g=game_load((int)$row['id']);
    if($g&&$g['status']==='active'&&(int)$g['base']===0&&(int)$g['turn_at']<now_ms()-ABANDON_AUTO_MS){
      $toMove=Eng::parse($g['fen'])['t'];
      if($g['ai_color'])finish_game($g,null,'abort');   // a game vs the computer left alone: just close it (no money)
      else { chat_add((int)$g['id'],null,'','No move for '.(ABANDON_AUTO_MS/3600000).' hours - the game was settled automatically.','system'); finish_game($g,Eng::other($toMove),'abandonment'); }
    }
    DB()->commit();
  }
  $demoLive=(int)DB()->query("SELECT COUNT(*) FROM games WHERE demo=1 AND status='active'")->fetchColumn();
  if($demoLive===0&&(int)meta_get('demo_at')<$now-15000){
    meta_set('demo_at',(string)$now);
    $cycle=(int)meta_get('demo_cycle');meta_set('demo_cycle',(string)($cycle+1));
    $houses=DB()->query('SELECT * FROM users WHERE house=1 ORDER BY RANDOM() LIMIT 2')->fetchAll(PDO::FETCH_ASSOC);
    if(count($houses)===2){
      tx_begin();
      $g=make_game($houses[0],['variant'=>VARIANTS[$cycle%3],'base'=>600,'inc'=>0,'opp'=>'human','side'=>'w','rated'=>false,'wager'=>0]);
      $g['black']=(int)$houses[1]['id'];$g['demo']=1;$g['ai_level']=1;$g['ai_color']='w';$g['status']='active';$g['started']=$now;
      $g['base']=1800;$g['cw']=$g['cb']=1800000;   // 30 min each: room for the slow 20-30 s exhibition pace (not a lobby time control)
      game_save($g); DB()->prepare('UPDATE games SET base=1800 WHERE id=?')->execute([$g['id']]);
      for($i=0;$i<4&&$g['status']==='active';$i++){ $st=Eng::parse($g['fen']);$m=Eng::aiMove($st,$g['variant'],1); if($m)commit_move($g,$m,800); }
      chat_add((int)$g['id'],null,'','Exhibition table — the house regulars are playing. Spectators welcome.','system');
      DB()->commit();
    }
  }
  $openHouse=(int)DB()->query("SELECT COUNT(*) FROM games g JOIN users u ON u.id=COALESCE(g.white,g.black) WHERE g.status='open' AND g.priv=0 AND u.house=1")->fetchColumn();
  if($openHouse<2){
    $house=DB()->query('SELECT * FROM users WHERE house=1 ORDER BY RANDOM() LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    if($house){
      $tcs=[[180,2],[300,0],[600,0]]; $tc=$tcs[array_rand($tcs)];
      $wager=0;                                            // house tables are free (real EVOTE)
      tx_begin();
      $g=make_game($house,['variant'=>VARIANTS[array_rand(VARIANTS)],'base'=>$tc[0],'inc'=>$tc[1],'opp'=>'human','side'=>random_int(0,1)?'w':'b','rated'=>true,'wager'=>$wager]);
      $g['ai_level']=2;$g['ai_color']=seat_color($g,(int)$house['id']);game_save($g);
      DB()->commit();
    }
  }
 }catch(Throwable $e){ if(DB()->inTransaction())DB()->rollBack(); error_log('[gambit sweep] '.$e->getMessage()); }
}
function build_state(array $g,?array $me,int $have,int $chatSince):array{
  tick_game($g);
  $moves=json_decode($g['moves'],true);$len=count($moves);
  $st=Eng::parse($g['fen']);
  $board=$len?end($moves)['b']:Eng::boardStr($st['b']);
  $now=now_ms();$elapsed=$g['status']==='active'?$now-(int)$g['turn_at']:0;
  $cw=(int)$g['cw']-($st['t']==='w'?$elapsed:0); $cb=(int)$g['cb']-($st['t']==='b'?$elapsed:0);
  $myColor=$me?seat_color($g,(int)$me['id']):null;
  if($me&&!$myColor){ DB()->prepare('INSERT INTO spec(gid,uid,at)VALUES(?,?,?)ON CONFLICT(gid,uid)DO UPDATE SET at=excluded.at')->execute([$g['id'],$me['id'],$now]); }
  $ss=DB()->prepare('SELECT COUNT(*) FROM spec WHERE gid=? AND at>?');$ss->execute([$g['id'],$now-12000]);$specs=(int)$ss->fetchColumn();
  $legal=[];
  if($myColor&&$g['status']==='active'&&$st['t']===$myColor&&$g['ai_color']!==$myColor){
    foreach(Eng::legal($st,$g['variant']) as $m)$legal[]=['f'=>$m['f'],'t'=>$m['t'],'p'=>$m['p']];
  }
  $ck=$g['status']==='active'?(Eng::inCheck($st,$g['variant'])?Eng::kingSq($st['b'],$st['t']):-1):($len?end($moves)['ck']:-1);
  $reset=$have>$len; $slice=$reset?$moves:array_slice($moves,$have);
  $wu=$g['white']?user_load((int)$g['white']):null;$bu=$g['black']?user_load((int)$g['black']):null;
  return ['ok'=>true,'id'=>(int)$g['id'],'code'=>$g['code'],'variant'=>$g['variant'],'base'=>(int)$g['base'],'inc'=>(int)$g['inc'],
    'rated'=>(int)$g['rated'],'wager'=>ev((int)$g['wager']),'priv'=>(int)$g['priv'],'demo'=>(int)$g['demo'],'status'=>$g['status'],
    'turn'=>$st['t'],'board'=>$board,'ck'=>$ck,'legal'=>$legal,'moves'=>$slice,'len'=>$len,'reset'=>$reset,
    'w'=>user_pub($wu),'b'=>user_pub($bu),'my'=>$myColor??'spec','cw'=>max(0,$cw),'cb'=>max(0,$cb),'now'=>$now,
    'draw_by'=>$g['draw_by']?(int)$g['draw_by']:null,'claim_in'=>($myColor&&$myColor!==$st['t'])?abandon_wait_ms($g):null,'result'=>$g['result'],'reason'=>$g['reason'],
    'winner'=>$g['winner']?(int)$g['winner']:null,'dw'=>(int)$g['dw'],'db'=>(int)$g['db'],'pw'=>ev((int)$g['pw']),'pb'=>ev((int)$g['pb']),
    'specs'=>$specs,'ai_level'=>$g['ai_level']?(int)$g['ai_level']:null,'ai_color'=>$g['ai_color'],
    'chat'=>chat_rows((int)$g['id'],$chatSince),
    'me_lite'=>$me?['credits'=>ev((int)$me['credits']),'rating'=>(int)$me['rating']]:null];
}
/* ═════════════ SEED (resumable — safe on partial databases) ═════════════ */
function seed_hall():void{
  if(meta_get('seeded')==='1')return;
  $ensure=function(string $name,int $house,int $ai):array{ return user_by_name($name)?:make_user($name,null,$house,$ai); };
  $engine=$ensure('gambit-engine',0,1);
  DB()->prepare('UPDATE users SET rating=1500 WHERE id=?')->execute([$engine['id']]);
  $names=['night_owl64','zugzwang_zoe','pawnstar','en_passant_ed','rook_ie','tempo_tina','fianchetto_fi','blunderbuss','stalemate_sam','capa_fan'];
  $rates=[1738,1655,1512,1480,1596,1424,1377,1305,1240,1690];
  $creds=[0,0,0,0,0,0,0,0,0,0];                            // house accounts hold no EVOTE
  $houses=[];
  foreach($names as $i=>$n){
    $u=$ensure($n,1,0);
    DB()->prepare('UPDATE users SET rating=?,gp=?,w=?,l=?,d=?,credits=? WHERE id=?')
      ->execute([$rates[$i],40+$i*17,intdiv(40+$i*17,2)+3,intdiv(40+$i*17,2)-4,7,$creds[$i],$u['id']]);
    $houses[]=user_load((int)$u['id']);
  }
  if((int)DB()->query('SELECT COUNT(*) FROM games')->fetchColumn()===0){
    $play=function(array $a,array $b,string $v,int $level,int $maxPlies,?array $script,int $wager,int $agoMs)use($houses){
      $g=make_game($a,['variant'=>$v,'base'=>180,'inc'=>2,'opp'=>'human','side'=>'w','rated'=>true,'wager'=>$wager]);
      $g['black']=(int)$b['id'];$g['status']='active';$g['started']=now_ms();game_save($g);
      if($wager>0)credit_op((int)$b['id'],-$wager,'wager escrow',$g['id']);
      chat_add((int)$g['id'],null,'','Table opened · '.$v.' · '.tc_label($g),'system');
      tx_begin();
      $plies=0;
      if($script){ foreach($script as $mv){ if($g['status']!=='active')break;
        $st=Eng::parse($g['fen']);$f=Eng::sqIdx(substr($mv,0,2));$t=Eng::sqIdx(substr($mv,2,2));
        foreach(Eng::legal($st,$v) as $m)if($m['f']===$f&&$m['t']===$t){commit_move($g,$m,2200);$plies++;break;} } }
      while($g['status']==='active'&&$plies<$maxPlies){
        $st=Eng::parse($g['fen']);$m=Eng::aiMove($st,$v,$level); if(!$m)break;
        commit_move($g,$m,2500);$plies++;
      }
      if($g['status']==='active')finish_game($g,random_int(0,1)?'w':'b','resignation');
      DB()->commit();
      $end=now_ms()-$agoMs;
      DB()->prepare('UPDATE games SET created=?,started=?,ended=? WHERE id=?')->execute([$end-900000,$end-880000,$end,$g['id']]);
      chat_add((int)$g['id'],(int)$a['id'],$a['username'],'gg, tough one','user');
      chat_add((int)$g['id'],(int)$b['id'],$b['username'],'gg — rematch soon','user');
    };
    $play($houses[9],$houses[2],'standard',1,20,['e2e4','e7e5','f1c4','b8c6','d1h5','g8f6','h5f7'],0,5*60000);
    $play($houses[7],$houses[0],'standard',1,20,['f2f3','e7e5','g2g4','d8h4'],0,22*60000);
    $play($houses[1],$houses[4],'atomic',2,46,null,0,48*60000);
    $play($houses[5],$houses[6],'antichess',2,60,null,0,95*60000);
    $play($houses[3],$houses[8],'standard',2,40,null,0,3*3600000);
    $play($houses[0],$houses[9],'atomic',2,46,null,0,6*3600000);
  }
  if((int)DB()->query('SELECT COUNT(*) FROM chats WHERE gid IS NULL')->fetchColumn()===0){
    $lines=[[$houses[0],'anyone up for 3+2 atomic? the hall feels slow tonight',52],[$houses[1],'that explosion finish earlier was brutal 😅',44],[$houses[2],'gg ed — your flag had no mercy',31],[$houses[4],'watching table 1, zoe is cooking',18],[$houses[3],'suicide chess is the only honest chess. lose everything.',7]];
    foreach($lines as[$u,$b,$min])chat_add(null,(int)$u['id'],$u['username'],$b,'user');
    $i=0; foreach(DB()->query('SELECT id FROM chats WHERE gid IS NULL ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $c){ DB()->prepare('UPDATE chats SET at=? WHERE id=?')->execute([now_ms()-(52-$i*9)*60000,$c['id']]);$i++; }
    chat_add(null,null,'','Welcome to Gambit Hall — be kind, play fast. House regulars keep tables warm.','system');
  }
  meta_set('demo_at','0');
  meta_set('seeded','1');
}
try{ evote_migrate(); }catch(Throwable $e){ if(DB()->inTransaction())DB()->rollBack(); error_log('[gambit evote] '.$e->getMessage()); }
try{ seed_hall(); }catch(Throwable $e){ if(DB()->inTransaction())DB()->rollBack(); error_log('[gambit seed] '.$e->getMessage()); }
/* everything the site owes: account balances + stakes held on open (1x) and running (2x) tables */
eg_add_liability(fn()=>(int)DB()->query("SELECT COALESCE((SELECT SUM(credits) FROM users),0)+COALESCE((SELECT SUM(CASE status WHEN 'open' THEN wager WHEN 'active' THEN 2*wager ELSE 0 END) FROM games),0)")->fetchColumn());
eg_route();                                            // ?admin = wallet / bankroll admin
/* ═════════════ API ROUTER ═════════════ */
$api=$_GET['api']??null;
if($api!==null){
  try{
    $U=auth_user();
    $in=($_SERVER['REQUEST_METHOD']??'GET')==='POST'?body_json():$_GET;
    switch($api){
      case 'bootstrap':{
        if(!$U){ $name='guest_'.random_int(1000,9999); while(user_by_name($name))$name='guest_'.random_int(1000,9999);
          $U=make_user($name); set_sess(dec_payload($U['tok_enc'])); }
        jout(['ok'=>true,'me'=>me_payload($U),'now'=>now_ms()]);
      }
      case 'claim':{ need_post(); if(!$U)aerr('No session',401); csrf_check($U);
        if($U['pass']!==null||(int)$U['house']||(int)$U['ai'])aerr('This account is already claimed — sign out to start fresh');
        $name=trim((string)($in['username']??'')); $pass=(string)($in['password']??'');
        if(!preg_match('/^[A-Za-z0-9_]{3,18}$/',$name))aerr('Username: 3–18 letters, digits or _');
        if(strlen($pass)<6)aerr('Password needs 6+ characters');
        if(user_by_name($name))aerr('That name is taken');
        DB()->prepare('UPDATE users SET username=?,pass=? WHERE id=?')->execute([$name,password_hash($pass,PASSWORD_DEFAULT),$U['id']]);
        jout(['ok'=>true,'me'=>me_payload(user_load((int)$U['id']))]);
      }
      case 'login':{ need_post();
        $u=user_by_name(trim((string)($in['username']??'')));
        if(!$u||!$u['pass']||!password_verify((string)($in['password']??''),$u['pass']))aerr('Wrong name or password',403);
        if((int)$u['ai'])aerr('That account cannot sign in');
        set_sess(dec_payload($u['tok_enc'])); touch_user($u);
        jout(['ok'=>true,'me'=>me_payload($u)]);
      }
      case 'keylogin':{ need_post();
        $tok=preg_replace('/\s+/','',(string)($in['token']??''));
        $s=DB()->prepare('SELECT * FROM users WHERE tok_hash=?');$s->execute([hash('sha256',$tok)]);$u=$s->fetch(PDO::FETCH_ASSOC);
        if(!$u||(int)$u['ai'])aerr('Unknown login key',403);
        set_sess(dec_payload($u['tok_enc'])); touch_user($u);
        jout(['ok'=>true,'me'=>me_payload($u)]);
      }
      case 'logout':{ need_post(); if($U)csrf_check($U);
        setcookie('gh_sess','',['expires'=>time()-3600,'path'=>'/']);
        $name='guest_'.random_int(1000,9999); while(user_by_name($name))$name='guest_'.random_int(1000,9999);
        $U=make_user($name); set_sess(dec_payload($U['tok_enc']));
        jout(['ok'=>true,'me'=>me_payload($U)]);
      }
      case 'faucet':{ aerr('There is no free faucet: balances are real EVOTE. Deposit in the Account panel.',410); }
      case 'ev_deposit':{ need_post(); if(!$U)aerr('No session',401); csrf_check($U);
        if(eg_site_addr()==='')aerr('EVOTE deposits are not set up yet - the admin has to load the site wallet first.');
        if($U['pass']===null||(int)$U['house']||(int)$U['ai'])aerr('Claim a name & password first, so your EVOTE is tied to an account you can sign back into.');
        $uid=(int)$U['id']; $body=ev_user_errors(fn()=>eg_redeem_body((string)($in['voucher']??'')));
        $res=ev_user_errors(fn()=>eg_lock(function()use($body,$uid){
          $r=eg_evote('redeem',$body);                       // network call: before the transaction
          tx_begin();
          try{
            $credit=0;$from='';$notes=[];
            foreach($r['items']??[] as $it){
              if(($it['status']??'')!=='deposited'||($it['to']??'')!==eg_site_addr()){ $notes[]=($it['status']??'?').(isset($it['err'])?': '.$it['err']:''); continue; }
              $ins=DB()->prepare('INSERT OR IGNORE INTO eg_deposits(line_hash,player,weight,from_addr,ts) VALUES(?,?,?,?,?)');
              $ins->execute([$it['hash'],'user:'.$uid,(int)$it['amount'],(string)$it['from'],time()]);
              if($ins->rowCount()===1){ $credit+=(int)$it['amount']; $from=$from?:(string)$it['from']; }
            }
            if($credit>0)credit_op($uid,$credit*EG_M,'EVOTE deposit');
            DB()->commit();
            return ['credit'=>$credit,'notes'=>$notes];
          }catch(Throwable $e){ if(DB()->inTransaction())DB()->rollBack(); throw $e; }
        }));
        if($res['credit']<=0)aerr('Nothing was credited - is the voucher made out to this site\'s address, and not used before?'.($res['notes']?' ('.implode('; ',array_slice($res['notes'],0,3)).')':''));
        jout(['ok'=>true,'credited'=>$res['credit'],'me'=>me_payload(user_load($uid))]);
      }
      case 'ev_withdraw':{ need_post(); if(!$U)aerr('No session',401); csrf_check($U);
        $to=trim((string)($in['to']??'')); $wRaw=trim((string)($in['weight']??'')); $w=(int)$wRaw; $uid=(int)$U['id'];
        if(!eg_is_address($to))aerr('Enter a valid EVOTE address (key id or E2 address).');
        if($to===eg_site_addr())aerr('That is the site address - use your own.');
        if($w<1||(string)$w!==$wRaw)aerr('Withdraw a whole number of EVOTE (coins can\'t be split).');
        $res=ev_user_errors(fn()=>eg_lock(function()use($uid,$to,$w){
          $key=eg_site_key(); if(!$key)aerr('The site wallet is not loaded - ask the admin.');
          if((int)user_load($uid)['credits']<$w*EG_M)aerr('Not enough EVOTE: you have '.eg_fmt((int)user_load($uid)['credits']).' (stakes on your open tables are not part of it).');
          $plan=eg_send_coins($key,$to,$w);                    // an exact set of whole coins (or it explains why not)
          tx_begin();
          try{
            credit_op($uid,-$w*EG_M,'EVOTE withdrawal');
            DB()->prepare('INSERT INTO eg_cashouts(player,to_addr,weight,coins,status,ts) VALUES(?,?,?,?,?,?)')->execute(['user:'.$uid,$to,$w,$plan['coins'],'signing',time()]);
            $cid=(int)DB()->lastInsertId(); DB()->commit();
          }catch(Throwable $e){ if(DB()->inTransaction())DB()->rollBack(); throw $e; }
          $sent=0;$err='';
          try{ $r=eg_evote('redeem',['lines'=>$plan['lines'],'to'=>$to]); $sent=(int)($r['to']['weight']??0);
               foreach($r['items']??[] as $it)if(($it['status']??'')!=='deposited')$err.=($it['status']??'?').' '.($it['err']??'').'; '; }
          catch(Throwable $e){ $err=$e->getMessage(); }
          $sent=max(0,min($w,$sent));
          tx_begin();
          if($w-$sent>0)credit_op($uid,($w-$sent)*EG_M,'EVOTE withdrawal returned');
          DB()->prepare('UPDATE eg_cashouts SET status=?,detail=? WHERE id=?')->execute([$sent===$w?'sent':($sent?'partial':'failed'),trim($err),$cid]);
          DB()->commit();
          return ['sent'=>$sent,'err'=>trim($err)];
        }));
        if($res['sent']<=0)aerr('Withdrawal failed, your balance is unchanged: '.$res['err']);
        jout(['ok'=>true,'sent'=>$res['sent'],'note'=>$res['sent']<$w?'The rest is back on your balance ('.$res['err'].')':'','me'=>me_payload(user_load($uid))]);
      }
      case 'lobby':{ if(!$U)aerr('No session',401);
        sweep_hall(); $U=user_load((int)$U['id']);
        $open=[]; foreach(DB()->query("SELECT * FROM games WHERE status='open' AND (priv=0 OR white=".((int)$U['id'])." OR black=".((int)$U['id']).") ORDER BY id DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC) as $g){
          $host=$g['white']?user_load((int)$g['white']):user_load((int)$g['black']);
          $open[]=['id'=>(int)$g['id'],'host'=>user_pub($host),'seat'=>seat_color($g,(int)$host['id']),'variant'=>$g['variant'],'tc'=>tc_label($g),'rated'=>(int)$g['rated'],'wager'=>ev((int)$g['wager']),'priv'=>(int)$g['priv'],'mine'=>seat_color($g,(int)$U['id'])!==null];
        }
        $live=[]; foreach(DB()->query("SELECT * FROM games WHERE status='active' AND priv=0 ORDER BY last_mv DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC) as $g){
          $mv=json_decode($g['moves'],true);$st=Eng::parse($g['fen']);$el=now_ms()-(int)$g['turn_at'];
          $ss=DB()->prepare('SELECT COUNT(*) FROM spec WHERE gid=? AND at>?');$ss->execute([$g['id'],now_ms()-12000]);
          $live[]=['id'=>(int)$g['id'],'w'=>user_pub($g['white']?user_load((int)$g['white']):null),'b'=>user_pub($g['black']?user_load((int)$g['black']):null),
            'variant'=>$g['variant'],'tc'=>tc_label($g),'ply'=>count($mv),'b'=>$mv?end($mv)['b']:Eng::boardStr($st['b']),
            'cw'=>max(0,(int)$g['cw']-($st['t']==='w'?$el:0)),'cb'=>max(0,(int)$g['cb']-($st['t']==='b'?$el:0)),'base'=>(int)$g['base'],
            'demo'=>(int)$g['demo'],'specs'=>(int)$ss->fetchColumn(),'wager'=>ev((int)$g['wager'])];
        }
        $recent=[]; foreach(DB()->query("SELECT * FROM games WHERE status='finished' ORDER BY ended DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC) as $g){
          $recent[]=['id'=>(int)$g['id'],'w'=>user_pub($g['white']?user_load((int)$g['white']):null),'b'=>user_pub($g['black']?user_load((int)$g['black']):null),
            'result'=>$g['result'],'reason'=>$g['reason'],'variant'=>$g['variant'],'wager'=>ev((int)$g['wager']),'ended'=>(int)$g['ended'],'winner'=>$g['winner']?(int)$g['winner']:null,'dw'=>(int)$g['dw'],'db'=>(int)$g['db']];
        }
        $leaders=[]; foreach(DB()->query('SELECT * FROM users WHERE ai=0 ORDER BY rating DESC LIMIT 8')->fetchAll(PDO::FETCH_ASSOC) as $u)$leaders[]=user_pub($u);
        $online=[]; foreach(DB()->query('SELECT * FROM users WHERE ai=0 AND (house=1 OR seen>'.(now_ms()-75000).') ORDER BY rating DESC LIMIT 14')->fetchAll(PDO::FETCH_ASSOC) as $u)$online[]=user_pub($u);
        $myActive=null;
        $s=DB()->prepare("SELECT * FROM games WHERE status='active' AND (white=? OR black=?) LIMIT 1");$s->execute([$U['id'],$U['id']]);
        if($g=$s->fetch(PDO::FETCH_ASSOC)){ $opp=seat_color($g,(int)$U['id'])==='w'?$g['black']:$g['white']; $ou=$opp?user_load((int)$opp):null;
          $myActive=['id'=>(int)$g['id'],'opp'=>$ou?$ou['username']:'…','my_turn'=>Eng::parse($g['fen'])['t']===seat_color($g,(int)$U['id'])]; }
        jout(['ok'=>true,'open'=>$open,'live'=>$live,'recent'=>$recent,'leaders'=>$leaders,'online'=>$online,
          'stats'=>['online'=>count($online),'live'=>count($live),'moves'=>(int)meta_get('moves_'.date('Y-m-d'))],
          'chat'=>chat_rows(null,(int)($_GET['chat_since']??0)),'me'=>me_payload($U),'my_active'=>$myActive]);
      }
      case 'chat':{ need_post(); if(!$U)aerr('No session',401); csrf_check($U);
        if(now_ms()-(int)$U['chat_at']<600)aerr('Easy — one message at a time');
        $body=trim((string)($in['body']??'')); if($body==='')aerr('Empty message');
        $scope=$in['scope']??'lobby'; $gid=null;
        if($scope!=='lobby'){ $gid=(int)$scope; if(!game_load($gid))aerr('No such table'); }
        DB()->prepare('UPDATE users SET chat_at=? WHERE id=?')->execute([now_ms(),$U['id']]);
        $id=chat_add($gid,(int)$U['id'],$U['username'],$body);
        jout(['ok'=>true,'id'=>$id]);
      }
      case 'create':{ need_post(); if(!$U)aerr('No session',401); csrf_check($U);
        $wv=$in['wager']??0; if(!is_numeric($wv)||(float)$wv<0)aerr('Wager: an EVOTE amount (0 = no wager)');
        $in['wager']=(int)round((float)$wv*EG_M);                // EVOTE (up to 3 decimals) -> milli-EVOTE
        $cnt=DB()->prepare("SELECT COUNT(*) FROM games WHERE status='open' AND (white=? OR black=?)");$cnt->execute([$U['id'],$U['id']]);
        if((int)$cnt->fetchColumn()>=3)aerr('Close one of your open tables first (max 3)');
        tx_begin(); $U=user_load((int)$U['id']); $g=make_game($U,$in); DB()->commit();
        jout(['ok'=>true,'id'=>(int)$g['id'],'code'=>$g['code'],'status'=>$g['status']]);
      }
      case 'join':{ need_post(); if(!$U)aerr('No session',401); csrf_check($U);
        $byCode=isset($in['code'])&&$in['code']!=='';
        $g=$byCode?game_by_code((string)$in['code']):game_load((int)($in['id']??0));
        if(!$g)aerr('No such table — the link may have expired');
        if(seat_color($g,(int)$U['id'])!==null)jout(['ok'=>true,'id'=>(int)$g['id']]);
        if((int)$g['priv']&&!$byCode&&$g['status']==='open')aerr('This is a private table — ask the host for the invite link',403);
        if($g['status']==='open'){
          tx_begin();
          $g=game_load((int)$g['id']); $U=user_load((int)$U['id']);
          if(!$g||$g['status']!=='open'||($g['white']&&$g['black'])){ DB()->commit(); aerr('Someone else just took that seat',409); }
          if((int)$g['wager']>(int)$U['credits'])aerr('You need '.eg_fmt((int)$g['wager']).' EVOTE to sit at this table (you have '.eg_fmt((int)$U['credits']).')');
          if(!$g['white'])$g['white']=(int)$U['id']; else $g['black']=(int)$U['id'];
          if((int)$g['wager']>0)credit_op((int)$U['id'],-(int)$g['wager'],'wager escrow',(int)$g['id']);
          $host=seat_color($g,(int)$U['id'])==='w'?user_load((int)$g['black']):user_load((int)$g['white']);
          if($host&&(int)$host['house']){$g['ai_level']=2;$g['ai_color']=seat_color($g,(int)$host['id']);}
          $g['status']='active';$g['started']=now_ms();$g['turn_at']=now_ms();$g['last_mv']=now_ms();
          game_save($g);
          chat_add((int)$g['id'],null,'',$U['username'].' sits down as '.(seat_color($g,(int)$U['id'])==='w'?'White':'Black').'. Good luck!','system');
          if($g['ai_color']&&Eng::parse($g['fen'])['t']===$g['ai_color'])engine_reply($g);   // house plays White: it opens now
          DB()->commit();
          jout(['ok'=>true,'id'=>(int)$g['id']]);
        }
        jout(['ok'=>true,'id'=>(int)$g['id'],'spectate'=>true]);
      }
      case 'cancel':{ need_post(); if(!$U)aerr('No session',401); csrf_check($U);
        $g=game_load((int)($in['id']??0)); if(!$g)aerr('No such table');
        if($g['status']!=='open'||seat_color($g,(int)$U['id'])===null)aerr('Only your own open table can be cancelled');
        tx_begin(); $g=game_load((int)$g['id']);
        if($g['status']!=='open')aerr('Someone already sat down at that table',409);
        finish_game($g,null,'cancelled'); DB()->commit();
        jout(['ok'=>true]);
      }
      case 'game':{ if(!$U)aerr('No session',401);
        $g=game_load((int)($_GET['id']??0)); if(!$g)aerr('No such table');
        if(demo_due($g)){ demo_step((int)$g['id']); $g=game_load((int)$g['id']); }   // watching moves the exhibition along
        if(!(int)$g['demo']&&$g['status']==='active'&&$g['ai_color']&&Eng::parse($g['fen'])['t']===$g['ai_color']){   // safe: re-checked inside the locked transaction
          tx_begin(); $g=game_load((int)$g['id']);
          if($g['status']==='active'&&$g['ai_color']&&Eng::parse($g['fen'])['t']===$g['ai_color'])engine_reply($g);
          DB()->commit(); $g=game_load((int)$g['id']);
        }
        jout(build_state($g,$U,(int)($_GET['have']??0),(int)($_GET['chat_since']??0)));
      }
      case 'move':{ need_post(); if(!$U)aerr('No session',401); csrf_check($U);
        tx_begin();
        try{
          $g=game_load((int)($in['id']??0)); if(!$g)aerr('No such table');
          if($g['status']!=='active')aerr('This game is not in play');
          $color=seat_color($g,(int)$U['id']); if(!$color)aerr('You are spectating this table');
          $st=Eng::parse($g['fen']);
          if($st['t']!==$color)aerr('Not your turn');
          if($g['ai_color']===$color)aerr('That seat is engine-driven');
          $moves=json_decode($g['moves'],true);
          if((int)($in['ply']??-1)!==count($moves)){ DB()->commit(); jout(['ok'=>false,'error'=>'Out of sync — refreshing','resync'=>true],409); }
          $f=$in['f']??null;$t=$in['t']??null;
          if(is_string($f))$f=Eng::sqIdx($f); if(is_string($t))$t=Eng::sqIdx($t);
          $m=['f'=>(int)$f,'t'=>(int)$t,'p'=>(string)($in['p']??''),'fl'=>''];
          commit_move($g,$m,max(0,now_ms()-(int)$g['turn_at']));
          if($g['status']==='active'&&$g['ai_color']&&Eng::parse($g['fen'])['t']===$g['ai_color'])engine_reply($g);
          DB()->commit();
        }catch(Throwable $e){ if(DB()->inTransaction())DB()->rollBack(); throw $e; }
        $g=game_load((int)$g['id']);
        jout(build_state($g,$U,(int)($in['ply']??0),(int)($in['chat_since']??0)));
      }
      case 'resign':{ need_post(); if(!$U)aerr('No session',401); csrf_check($U);
        $g=game_load((int)($in['id']??0)); if(!$g||$g['status']!=='active')aerr('No live game');
        $c=seat_color($g,(int)$U['id']); if(!$c)aerr('You are not seated here');
        tx_begin(); $g=game_load((int)$g['id']); if($g['status']!=='active')aerr('The game is already over',409);
        finish_game($g,Eng::other($c),'resignation'); DB()->commit();
        jout(['ok'=>true]);
      }
      case 'claim_win':{ need_post(); if(!$U)aerr('No session',401); csrf_check($U);   // ('claim' = claiming a guest account)
        $g=game_load((int)($in['id']??0)); if(!$g||$g['status']!=='active')aerr('No live game');
        $c=seat_color($g,(int)$U['id']); if(!$c)aerr('You are not seated here');
        tx_begin(); $g=game_load((int)$g['id']); if($g['status']!=='active')aerr('The game is already over',409);
        if(Eng::parse($g['fen'])['t']===$c)aerr('It is your move - you can only claim while waiting for your opponent');
        $wait=abandon_wait_ms($g); if($wait===null)aerr('Only untimed games can be claimed (timed games end on the clock)');
        if($wait>0)aerr('You can claim '.ceil($wait/3600000).' h from now ('.(ABANDON_CLAIM_MS/3600000).' h after their last move)');
        chat_add((int)$g['id'],null,'','Win claimed: no move for '.(ABANDON_CLAIM_MS/3600000).' hours.','system');
        finish_game($g,$c,'abandonment'); DB()->commit();
        jout(['ok'=>true]);
      }
      case 'abort':{ need_post(); if(!$U)aerr('No session',401); csrf_check($U);
        $g=game_load((int)($in['id']??0)); if(!$g||$g['status']!=='active')aerr('No live game');
        if(!seat_color($g,(int)$U['id']))aerr('You are not seated here');
        tx_begin(); $g=game_load((int)$g['id']); if($g['status']!=='active')aerr('The game is already over',409);
        if(count(json_decode($g['moves'],true))>=2)aerr('Abort is only possible before both sides move');
        finish_game($g,null,'abort'); DB()->commit();
        jout(['ok'=>true]);
      }
      case 'draw':{ need_post(); if(!$U)aerr('No session',401); csrf_check($U);
        $g=game_load((int)($in['id']??0)); if(!$g||$g['status']!=='active')aerr('No live game');
        $c=seat_color($g,(int)$U['id']); if(!$c)aerr('You are not seated here');
        $act=(string)($in['act']??'offer');
        tx_begin(); $g=game_load((int)$g['id']); if($g['status']!=='active')aerr('The game is already over',409);
        if($act==='offer'){
          if($g['ai_color']){ chat_add((int)$g['id'],null,'','The engine declines the draw offer.','system'); $g['draw_by']=null; game_save($g); }
          else{ $g['draw_by']=(int)$U['id']; game_save($g); chat_add((int)$g['id'],null,'',$U['username'].' offers a draw.','system'); }
        }elseif($act==='accept'){
          if($g['draw_by']&&(int)$g['draw_by']!==(int)$U['id'])finish_game($g,null,'agreement');
          else aerr('No draw offer to accept');
        }else{ $g['draw_by']=null; game_save($g); chat_add((int)$g['id'],null,'','Draw offer declined.','system'); }
        DB()->commit(); jout(['ok'=>true]);
      }
      case 'rematch':{ need_post(); if(!$U)aerr('No session',401); csrf_check($U);
        $g=game_load((int)($in['id']??0)); if(!$g||$g['status']!=='finished')aerr('Finish the game first');
        $c=seat_color($g,(int)$U['id']); if(!$c)aerr('You were not seated here');
        tx_begin(); $U=user_load((int)$U['id']);
        $wager=(int)$g['wager']; if($wager>(int)$U['credits'])$wager=0;
        $oppId0=$c==='w'?(int)$g['black']:(int)$g['white']; $opp0=$oppId0?user_load($oppId0):null;
        if($opp0&&((int)$opp0['ai']||(int)$opp0['house']))$wager=0;   // no wagers against the house
        $ng=make_game($U,['variant'=>$g['variant'],'base'=>(int)$g['base'],'inc'=>(int)$g['inc'],'opp'=>'human','side'=>Eng::other($c),'rated'=>(int)$g['rated'],'wager'=>$wager]);
        $oppId=$c==='w'?(int)$g['black']:(int)$g['white']; $opp=$oppId?user_load($oppId):null;
        if($opp&&((int)$opp['ai']||(int)$opp['house'])){
          if($c==='w')$ng['black']=$oppId; else $ng['white']=$oppId;
          if((int)$ng['wager']>0&&(int)$opp['credits']>=(int)$ng['wager']){ credit_op($oppId,-(int)$ng['wager'],'wager escrow',(int)$ng['id']); }
          else{ $ng['wager']=0; if($wager>0){credit_op((int)$U['id'],$wager,'wager refund · unmatched rematch',(int)$ng['id']);} }
          $ng['ai_level']=(int)($g['ai_level']?:2);$ng['ai_color']=$c;$ng['status']='active';$ng['started']=now_ms();$ng['turn_at']=now_ms();
          game_save($ng);
          if($ng['ai_color']==='w')engine_reply($ng);
          DB()->commit(); jout(['ok'=>true,'id'=>(int)$ng['id'],'active'=>true]);
        }
        chat_add(null,null,'',$U['username'].' posts a rematch · '.$g['variant'].' '.tc_label($g).' — first to the table takes the seat.','system');
        DB()->commit(); jout(['ok'=>true,'id'=>(int)$ng['id'],'active'=>false]);
      }
      case 'ranks':{ if(!$U)aerr('No session',401);
        $leaders=[]; foreach(DB()->query('SELECT * FROM users WHERE ai=0 ORDER BY rating DESC LIMIT 25')->fetchAll(PDO::FETCH_ASSOC) as $u)$leaders[]=user_pub($u);
        $recent=[]; foreach(DB()->query("SELECT * FROM games WHERE status='finished' ORDER BY ended DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC) as $g){
          $recent[]=['id'=>(int)$g['id'],'w'=>user_pub($g['white']?user_load((int)$g['white']):null),'b'=>user_pub($g['black']?user_load((int)$g['black']):null),
            'result'=>$g['result'],'reason'=>$g['reason'],'variant'=>$g['variant'],'wager'=>ev((int)$g['wager']),'ended'=>(int)$g['ended'],'winner'=>$g['winner']?(int)$g['winner']:null,'dw'=>(int)$g['dw'],'db'=>(int)$g['db']];
        }
        $s=DB()->prepare('SELECT COUNT(*)+1 FROM users WHERE ai=0 AND rating>?');$s->execute([$U['rating']]);
        jout(['ok'=>true,'leaders'=>$leaders,'recent'=>$recent,'my_rank'=>(int)$s->fetchColumn()]);
      }
      case 'history':{ if(!$U)aerr('No session',401);
        $s=DB()->prepare('SELECT * FROM games WHERE white=? OR black=? ORDER BY id DESC LIMIT 15');$s->execute([$U['id'],$U['id']]);
        $games=[]; foreach($s->fetchAll(PDO::FETCH_ASSOC) as $g){
          $c=seat_color($g,(int)$U['id']); $oid=$c==='w'?$g['black']:$g['white']; $o=$oid?user_load((int)$oid):null;
          $games[]=['id'=>(int)$g['id'],'variant'=>$g['variant'],'tc'=>tc_label($g),'status'=>$g['status'],'result'=>$g['result'],'reason'=>$g['reason'],
            'opp'=>$o?$o['username']:'waiting…','my'=>$c,'won'=>$g['winner']?(int)$g['winner']===(int)$U['id']:null,'at'=>(int)($g['ended']?:$g['created'])];
        }
        $s=DB()->prepare('SELECT delta,reason,at FROM ledger WHERE uid=? ORDER BY id DESC LIMIT 8');$s->execute([$U['id']]);
        jout(['ok'=>true,'games'=>$games,'ledger'=>array_map(fn($l)=>['delta'=>ev((int)$l['delta']),'reason'=>$l['reason'],'at'=>(int)$l['at']],$s->fetchAll(PDO::FETCH_ASSOC))]);
      }
      default: aerr('Unknown endpoint',404);
    }
  }catch(ApiErr $e){ if(DB()->inTransaction())DB()->rollBack(); jout(['ok'=>false,'error'=>$e->getMessage()],$e->code2); }
  catch(Throwable $e){ if(DB()->inTransaction())DB()->rollBack(); error_log('[gambit] '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine()); jout(['ok'=>false,'error'=>'Server hiccup — try again'],500); }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<title>Gambit Hall — live chess · atomic · suicide · EVOTE wagers</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'><circle cx='32' cy='32' r='30' fill='%23e6a83c'/><text x='32' y='45' font-size='38' text-anchor='middle' fill='%23241c12'>♞</text></svg>">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Fraunces:ital,opsz,wght@0,9..144,600;0,9..144,700;1,9..144,600&family=Space+Grotesk:wght@400;500;600;700&family=IBM+Plex+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Noto+Sans+Symbols+2&text=♔♕♖♗♘♙♚♛♜♝♞♟&display=swap" rel="stylesheet">
<style>
:root{
  --felt-950:#060f0a;--felt-900:#0a1710;--felt-850:#0e1d14;--felt-800:#12251a;--felt-700:#1a3524;--felt-600:#255232;--felt-500:#2f6b40;
  --line:#26402e;--line-soft:#1b3122;--ivory:#f2ead6;--ivory-dim:#c3cbb4;--muted:#8fa08c;
  --brass:#e6a83c;--brass-hi:#ffcf7d;--brass-deep:#b57e22;--blue:#5db2ff;--green:#7ede83;--red:#ff6257;--magenta:#d979ff;--ember:#ff7a3c;
  --acc:var(--brass);--sq-l:#e8d9b0;--sq-d:#8a6134;--frame:#241708;--pf:44px;
  --disp:'Fraunces',Georgia,serif;--body:'Space Grotesk',system-ui,sans-serif;--mono:'IBM Plex Mono',ui-monospace,monospace;
  --glyph:'Noto Sans Symbols 2','Segoe UI Symbol','Apple Symbols',sans-serif;
  --lampA:rgba(230,168,60,.14);--lampB:rgba(47,107,64,.22);
}
body[data-view="ranks"]{--lampB:rgba(93,178,255,.12)}
body[data-view="api"]{--lampA:rgba(126,222,131,.10);--lampB:rgba(20,60,35,.3)}
body[data-board="atomic"]{--sq-l:#d9c2a6;--sq-d:#6b3a24;--frame:#2a130a;--acc:var(--ember);--lampA:rgba(255,122,60,.16)}
body[data-board="antichess"]{--sq-l:#e3d3e6;--sq-d:#5d3a63;--frame:#1d0f24;--acc:var(--magenta);--lampA:rgba(217,121,255,.13)}
body[data-board="midnight"]{--sq-l:#b9c6d6;--sq-d:#3c4f66;--frame:#0d1420;--acc:var(--blue)}
body[data-board="standard"]{--acc:var(--brass)}
*{box-sizing:border-box;margin:0;padding:0}
html{scroll-behavior:smooth}
body{background:var(--felt-950);color:var(--ivory);font-family:var(--body);font-size:15px;line-height:1.5;min-height:100vh;overflow-x:hidden}
body.lock{overflow:hidden}
::selection{background:var(--brass);color:#241c12}
*{scrollbar-width:thin;scrollbar-color:var(--felt-600) var(--felt-900)}
::-webkit-scrollbar{width:10px;height:10px}
::-webkit-scrollbar-track{background:var(--felt-900)}
::-webkit-scrollbar-thumb{background:var(--felt-600);border-radius:6px;border:2px solid var(--felt-900)}
::-webkit-scrollbar-thumb:hover{background:var(--brass-deep)}
button{font-family:var(--body);cursor:pointer}
input,select,textarea{font-family:var(--body);color:var(--ivory)}
:focus-visible{outline:2px solid var(--brass);outline-offset:2px;border-radius:4px}
.bg{position:fixed;inset:0;z-index:-2;background:
  radial-gradient(1200px 700px at 15% -10%,var(--felt-800),transparent 60%),
  radial-gradient(1000px 800px at 110% 110%,var(--felt-800),transparent 55%),
  linear-gradient(160deg,var(--felt-950),var(--felt-900) 45%,#08130d)}
.lamp{position:fixed;border-radius:50%;filter:blur(10px);z-index:-1;pointer-events:none;transition:background 1.2s}
.lamp.a{width:64vmax;height:64vmax;top:-28vmax;left:-18vmax;background:radial-gradient(closest-side,var(--lampA),transparent 70%);animation:driftA 34s ease-in-out infinite alternate}
.lamp.b{width:70vmax;height:70vmax;bottom:-32vmax;right:-20vmax;background:radial-gradient(closest-side,var(--lampB),transparent 70%);animation:driftB 41s ease-in-out infinite alternate}
@keyframes driftA{to{transform:translate(9vmax,6vmax) scale(1.12)}}
@keyframes driftB{to{transform:translate(-8vmax,-7vmax) scale(1.08)}}
.grain{position:fixed;inset:-50%;z-index:120;pointer-events:none;opacity:.05;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='240' height='240'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='0.9' numOctaves='2'/%3E%3C/filter%3E%3Crect width='240' height='240' filter='url(%23n)' opacity='0.6'/%3E%3C/svg%3E");animation:grain 7s steps(6) infinite}
@keyframes grain{0%{transform:translate(0,0)}25%{transform:translate(-2%,3%)}50%{transform:translate(3%,-2%)}75%{transform:translate(-3%,-3%)}100%{transform:translate(2%,2%)}}
/* ── nav ── */
nav{position:fixed;top:0;left:0;right:0;height:64px;z-index:70;display:flex;align-items:center;gap:14px;padding:0 18px;background:rgba(6,15,10,.82);backdrop-filter:blur(14px);border-bottom:1px solid var(--line-soft)}
.brand{display:flex;align-items:center;gap:11px;cursor:pointer;user-select:none}
.brand .mark{width:38px;height:38px;border-radius:50%;background:linear-gradient(140deg,var(--brass-hi),var(--brass) 55%,var(--brass-deep));display:grid;place-items:center;font-family:var(--glyph);font-size:24px;color:#241c12;box-shadow:0 2px 12px rgba(230,168,60,.35)}
.brand h1{font-family:var(--disp);font-size:19px;font-weight:700;letter-spacing:.04em}
.brand small{display:block;font-family:var(--mono);font-size:9.5px;color:var(--muted);letter-spacing:.18em;text-transform:uppercase;margin-top:-2px}
.tabs{display:flex;gap:4px;margin-left:8px}
.tab{position:relative;background:none;border:0;color:var(--ivory-dim);font-weight:600;font-size:14px;padding:8px 13px;border-radius:9px;transition:.18s;display:flex;align-items:center;gap:7px}
.tab:hover{color:var(--ivory);background:var(--felt-800)}
.tab.on{color:var(--brass-hi)}
.tab.on::after{content:'';position:absolute;left:12px;right:12px;bottom:-1px;height:2px;background:linear-gradient(90deg,var(--brass),var(--brass-hi));border-radius:2px}
.tab .dot{width:7px;height:7px;border-radius:50%;background:var(--green);box-shadow:0 0 8px var(--green);animation:pulse 1.6s infinite}
@keyframes pulse{50%{opacity:.4}}
.nav-right{margin-left:auto;display:flex;align-items:center;gap:9px}
.chip{display:flex;align-items:center;gap:7px;background:var(--felt-850);border:1px solid var(--line);padding:6px 12px;border-radius:99px;font-family:var(--mono);font-size:13px;font-weight:600;white-space:nowrap}
.chip.coin{color:var(--brass-hi)}
.chip.rate{color:var(--ivory)}
.chip .gl{font-family:var(--glyph);font-size:15px}
.chip.flash{animation:chipflash .8s}
@keyframes chipflash{30%{box-shadow:0 0 0 3px rgba(230,168,60,.4);border-color:var(--brass)}}
.iconbtn{width:38px;height:38px;border-radius:10px;border:1px solid var(--line);background:var(--felt-850);color:var(--ivory-dim);display:grid;place-items:center;transition:.18s}
.iconbtn:hover{color:var(--brass-hi);border-color:var(--brass-deep);transform:translateY(-1px)}
.iconbtn svg{width:19px;height:19px}
.acctbtn{display:flex;align-items:center;gap:9px;background:var(--felt-850);border:1px solid var(--line);border-radius:99px;padding:5px 14px 5px 5px;color:var(--ivory);font-weight:600;font-size:13.5px;transition:.18s;max-width:190px}
.acctbtn:hover{border-color:var(--brass-deep)}
.acctbtn .name{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.avatar{width:28px;height:28px;border-radius:50%;display:grid;place-items:center;font-family:var(--disp);font-weight:700;font-size:14px;color:#12100a;flex:none}
main{padding:88px 20px 60px;max-width:1440px;margin:0 auto}
.view{display:none}
.view.on{display:block}
.view.on .reveal{animation:rise .55s cubic-bezier(.2,.7,.3,1) both;animation-delay:calc(var(--d,0)*70ms)}
@keyframes rise{from{opacity:0;transform:translateY(16px)}to{opacity:1;transform:none}}
/* ── shared ── */
.card{background:linear-gradient(170deg,var(--felt-850),var(--felt-900));border:1px solid var(--line);border-radius:15px;box-shadow:0 12px 34px rgba(0,0,0,.35)}
.card-h{display:flex;align-items:center;gap:9px;padding:14px 17px 11px;border-bottom:1px solid var(--line-soft)}
.card-h h3{font-family:var(--disp);font-size:17px;font-weight:600}
.card-h .meta{margin-left:auto;font-family:var(--mono);font-size:11.5px;color:var(--muted)}
.card-b{padding:14px 17px}
.lbl{font-family:var(--mono);font-size:10.5px;letter-spacing:.16em;text-transform:uppercase;color:var(--muted);margin-bottom:7px;display:block}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;border-radius:11px;font-weight:700;font-size:14px;padding:10px 18px;border:1px solid transparent;transition:.16s;user-select:none}
.btn:active{transform:scale(.97)}
.btn svg{width:16px;height:16px}
.btn.pri{background:linear-gradient(150deg,var(--brass-hi),var(--brass) 55%,var(--brass-deep));color:#241c12;box-shadow:0 4px 18px rgba(230,168,60,.3)}
.btn.pri:hover{box-shadow:0 6px 26px rgba(230,168,60,.5);transform:translateY(-1px)}
.btn.ghost{background:var(--felt-800);border-color:var(--line);color:var(--ivory)}
.btn.ghost:hover{border-color:var(--brass-deep);color:var(--brass-hi)}
.btn.danger{background:rgba(255,98,87,.08);border-color:rgba(255,98,87,.4);color:var(--red)}
.btn.danger:hover{background:rgba(255,98,87,.16)}
.btn.success{background:rgba(126,222,131,.1);border-color:rgba(126,222,131,.45);color:var(--green)}
.btn.sm{padding:6px 12px;font-size:12.5px;border-radius:9px}
.btn.big{width:100%;padding:13px;font-size:15.5px}
.btn[disabled]{opacity:.45;pointer-events:none}
.seg{display:flex;background:var(--felt-900);border:1px solid var(--line);border-radius:11px;padding:3px;gap:3px}
.seg button{flex:1;background:none;border:0;color:var(--muted);font-weight:600;font-size:13px;padding:8px 6px;border-radius:8px;transition:.15s;display:flex;align-items:center;justify-content:center;gap:6px}
.seg button .gl{font-family:var(--glyph);font-size:16px}
.seg button.on{background:var(--felt-700);color:var(--brass-hi);box-shadow:inset 0 0 0 1px var(--brass-deep)}
.seg button:hover:not(.on){color:var(--ivory)}
.switchrow{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:8px 0}
.switchrow .t{font-weight:600;font-size:13.5px}
.switchrow .s{font-size:11.5px;color:var(--muted)}
.switch{position:relative;width:42px;height:24px;flex:none;border-radius:99px;background:var(--felt-700);border:1px solid var(--line);transition:.2s;cursor:pointer}
.switch::after{content:'';position:absolute;top:2px;left:2px;width:18px;height:18px;border-radius:50%;background:var(--ivory-dim);transition:.2s}
.switch.on{background:var(--brass);border-color:var(--brass-deep)}
.switch.on::after{left:20px;background:#241c12}
.switch.dis{opacity:.4;pointer-events:none}
input[type=text],input[type=password],input[type=number],select,textarea{background:var(--felt-900);border:1px solid var(--line);border-radius:10px;padding:9px 12px;font-size:14px;width:100%;transition:.15s}
input:focus,select:focus,textarea:focus{border-color:var(--brass-deep);outline:none;box-shadow:0 0 0 3px rgba(230,168,60,.15)}
select{appearance:none;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='10' height='6'%3E%3Cpath d='M1 1l4 4 4-4' stroke='%23e6a83c' fill='none' stroke-width='1.6'/%3E%3C/svg%3E");background-repeat:no-repeat;background-position:right 12px center;padding-right:30px}
.vtag{display:inline-flex;align-items:center;gap:5px;font-family:var(--mono);font-size:10.5px;font-weight:600;letter-spacing:.06em;padding:3px 9px;border-radius:99px;text-transform:uppercase}
.vtag.standard{color:var(--brass-hi);background:rgba(230,168,60,.12);border:1px solid rgba(230,168,60,.35)}
.vtag.atomic{color:var(--ember);background:rgba(255,122,60,.12);border:1px solid rgba(255,122,60,.4)}
.vtag.antichess{color:var(--magenta);background:rgba(217,121,255,.12);border:1px solid rgba(217,121,255,.4)}
.mtag{font-family:var(--mono);font-size:11px;color:var(--ivory-dim);background:var(--felt-800);border:1px solid var(--line);padding:3px 8px;border-radius:99px;white-space:nowrap}
.mtag.wager{color:var(--brass-hi);border-color:rgba(230,168,60,.4)}
.mtag.house{color:var(--blue);border-color:rgba(93,178,255,.35)}
.mtag.live{color:var(--green);border-color:rgba(126,222,131,.4)}
.mtag.demo{color:var(--blue);border-color:rgba(93,178,255,.35)}
.empty{padding:22px 14px;text-align:center;color:var(--muted);font-size:13.5px;font-style:italic}
.ago{font-family:var(--mono);font-size:10.5px;color:var(--muted);white-space:nowrap}
/* ── lobby ── */
.hero{position:relative;padding:26px 6px 24px;overflow:visible}
.hero .wm{position:absolute;right:-10px;top:-58px;font-family:var(--glyph);font-size:250px;color:var(--felt-700);opacity:.4;transform:rotate(-9deg);pointer-events:none;user-select:none;line-height:1}
.hero h2{font-family:var(--disp);font-size:clamp(34px,4.6vw,58px);font-weight:700;line-height:1.05;letter-spacing:-.01em}
.hero h2 em{color:var(--brass-hi);font-style:italic}
.hero p{color:var(--ivory-dim);margin-top:9px;font-size:15.5px;max-width:560px}
.statrow{display:flex;gap:10px;margin-top:17px;flex-wrap:wrap}
.stat{display:flex;align-items:baseline;gap:8px;background:var(--felt-850);border:1px solid var(--line);border-radius:12px;padding:8px 15px}
.stat b{font-family:var(--mono);font-size:20px;color:var(--brass-hi)}
.stat span{font-size:11.5px;color:var(--muted);text-transform:uppercase;letter-spacing:.1em;font-family:var(--mono)}
.stat .live-dot{width:8px;height:8px;border-radius:50%;background:var(--green);box-shadow:0 0 9px var(--green);animation:pulse 1.6s infinite;align-self:center}
.welcome{display:flex;align-items:center;gap:12px;margin-top:16px;background:linear-gradient(90deg,rgba(230,168,60,.12),transparent);border:1px solid rgba(230,168,60,.3);border-radius:12px;padding:10px 14px;font-size:13.5px;max-width:640px}
.welcome .x{margin-left:auto;background:none;border:0;color:var(--muted);font-size:17px}
.lobby-grid{display:grid;grid-template-columns:340px 1fr 320px;gap:16px;align-items:start;margin-top:8px}
.col{display:flex;flex-direction:column;gap:16px;min-width:0}
.vcards{display:grid;gap:8px}
.vcard{display:flex;gap:11px;align-items:center;text-align:left;background:var(--felt-900);border:1px solid var(--line);border-radius:12px;padding:10px 12px;color:var(--ivory);transition:.16s}
.vcard:hover{transform:translateX(3px);border-color:var(--brass-deep)}
.vcard .vi{width:38px;height:38px;border-radius:10px;display:grid;place-items:center;font-size:21px;flex:none;font-family:var(--glyph)}
.vcard.standard .vi{background:rgba(230,168,60,.14);color:var(--brass-hi)}
.vcard.atomic .vi{background:rgba(255,122,60,.14);color:var(--ember)}
.vcard.antichess .vi{background:rgba(217,121,255,.14);color:var(--magenta)}
.vcard b{font-size:14px;display:block}
.vcard small{color:var(--muted);font-size:11.5px;line-height:1.35;display:block}
.vcard.on.standard{border-color:var(--brass);box-shadow:0 0 0 1px var(--brass),0 4px 18px rgba(230,168,60,.2)}
.vcard.on.atomic{border-color:var(--ember);box-shadow:0 0 0 1px var(--ember),0 4px 18px rgba(255,122,60,.22)}
.vcard.on.antichess{border-color:var(--magenta);box-shadow:0 0 0 1px var(--magenta),0 4px 18px rgba(217,121,255,.22)}
.tcchips{display:grid;grid-template-columns:repeat(3,1fr);gap:7px}
.tcchip{background:var(--felt-900);border:1px solid var(--line);border-radius:10px;padding:8px 4px;color:var(--ivory-dim);text-align:center;transition:.15s}
.tcchip b{font-family:var(--mono);font-size:14px;display:block;color:var(--ivory)}
.tcchip small{font-size:9.5px;text-transform:uppercase;letter-spacing:.08em;color:var(--muted)}
.tcchip.on{border-color:var(--brass);background:rgba(230,168,60,.1)}
.tcchip.on b{color:var(--brass-hi)}
.tcchip:hover:not(.on){border-color:var(--brass-deep)}
.wagerrow{display:flex;align-items:center;gap:8px}
.stepper{display:flex;align-items:center;border:1px solid var(--line);border-radius:10px;overflow:hidden;background:var(--felt-900)}
.stepper button{width:34px;height:38px;background:var(--felt-800);border:0;color:var(--brass-hi);font-size:18px;font-weight:700}
.stepper button:hover{background:var(--felt-700)}
.stepper input{width:74px;border:0;border-radius:0;text-align:center;font-family:var(--mono);font-weight:600;font-size:15px;background:transparent;padding:8px 2px}
.stepper input:focus{box-shadow:none}
.wpresets{display:flex;gap:5px;flex-wrap:wrap}
.wpresets button{background:var(--felt-900);border:1px solid var(--line);color:var(--ivory-dim);font-family:var(--mono);font-size:11.5px;padding:5px 9px;border-radius:8px}
.wpresets button.on{color:var(--brass-hi);border-color:var(--brass)}
.hintline{font-size:11.5px;color:var(--muted);margin-top:7px}
.hintline.warn{color:var(--red)}
.crow{display:flex;align-items:center;gap:11px;padding:11px 14px;border-bottom:1px solid var(--line-soft);transition:.15s}
.crow:last-child{border-bottom:0}
.crow:hover{background:rgba(255,255,255,.02)}
.crow .who{min-width:0;flex:1}
.crow .who b{font-size:13.5px;display:flex;align-items:center;gap:7px;overflow:hidden}
.crow .who b .nm{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.crow .who .sub{display:flex;gap:6px;margin-top:4px;flex-wrap:wrap;align-items:center}
.crow .rt{font-family:var(--mono);font-size:11px;color:var(--muted)}
.mini{display:grid;grid-template-columns:repeat(8,1fr);width:84px;height:84px;border-radius:6px;overflow:hidden;border:2px solid var(--frame);flex:none}
.mini i{display:grid;place-items:center;font-style:normal;font-family:var(--glyph);font-size:9.5px;line-height:1}
.mini i.l{background:var(--sq-l)}.mini i.d{background:var(--sq-d)}
.mini i .pw{color:#f6eed9;text-shadow:0 0 1px #3a2c14}
.mini i .pb{color:#241a10}
.feedrow{display:flex;align-items:center;gap:9px;padding:9px 14px;border-bottom:1px solid var(--line-soft);font-size:12.5px;flex-wrap:wrap}
.feedrow:last-child{border-bottom:0}
.feedrow .win{color:var(--green);font-weight:700}
.feedrow .lose{color:var(--red);opacity:.85}
.feedrow .draw{color:var(--ivory-dim);font-weight:700}
.feedrow .cr{font-family:var(--mono);color:var(--brass-hi);font-size:11px}
.chatcard{position:sticky;top:80px;display:flex;flex-direction:column;max-height:calc(100vh - 100px)}
.online-strip{display:flex;gap:6px;padding:10px 14px;border-bottom:1px solid var(--line-soft);flex-wrap:wrap;align-items:center}
.online-strip .avatar{width:24px;height:24px;font-size:11px;cursor:default}
.online-strip .cnt{font-family:var(--mono);font-size:10.5px;color:var(--green);margin-left:auto}
.chatlist{flex:1;overflow-y:auto;padding:11px 14px;display:flex;flex-direction:column;gap:8px;min-height:180px}
.msg{font-size:13px;line-height:1.45;word-break:break-word;animation:msgin .25s both}
@keyframes msgin{from{opacity:0;transform:translateY(5px)}}
.msg .au{font-weight:700;margin-right:6px}
.msg .tm{font-family:var(--mono);font-size:9.5px;color:var(--muted);margin-left:6px}
.msg.sys{color:var(--brass);opacity:.85;font-style:italic;font-size:12px}
.msg.sys::before{content:'· '}
.chat-in{display:flex;gap:8px;padding:11px 12px;border-top:1px solid var(--line-soft)}
.chat-in input{flex:1}
.chat-in button{flex:none;width:42px;border-radius:10px;border:0;background:linear-gradient(150deg,var(--brass-hi),var(--brass-deep));color:#241c12;display:grid;place-items:center}
.chat-in button svg{width:17px;height:17px}
.quickrow{display:flex;gap:5px;padding:8px 12px 0;flex-wrap:wrap}
.quickrow button{background:var(--felt-800);border:1px solid var(--line);color:var(--ivory-dim);font-size:11px;padding:4px 9px;border-radius:99px}
.quickrow button:hover{color:var(--brass-hi);border-color:var(--brass-deep)}
/* ── game ── */
.game-grid{display:grid;grid-template-columns:minmax(0,1fr) 350px;gap:18px;align-items:start}
.board-col{display:flex;flex-direction:column;gap:10px;min-width:0;align-items:center}
.pcard{display:flex;align-items:center;gap:11px;width:100%;max-width:660px;background:var(--felt-850);border:1px solid var(--line);border-radius:13px;padding:9px 13px;transition:.25s}
.pcard.turn{border-color:var(--acc);box-shadow:0 0 0 1px var(--acc),0 4px 20px rgba(0,0,0,.3)}
.pcard .avatar{width:36px;height:36px;font-size:17px}
.pcard .pinfo{min-width:0;flex:1}
.pcard .pinfo b{font-size:14.5px;display:flex;gap:7px;align-items:center}
.pcard .pinfo b .nm{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.pcard .tray{display:flex;align-items:center;gap:1px;min-height:19px;flex-wrap:wrap;margin-top:2px}
.pcard .tray span{font-family:var(--glyph);font-size:15px;line-height:1;animation:pop .3s both}
.pcard .tray .pw{color:#e9dfc6;text-shadow:0 0 1px #3a2c14}
.pcard .tray .pb{color:#4a3b28;text-shadow:0 0 1px rgba(255,220,150,.4)}
.pcard .tray .adv{font-family:var(--mono);font-size:11px;color:var(--green);margin-left:5px;font-weight:600}
@keyframes pop{from{transform:scale(.3);opacity:0}}
.clock{font-family:var(--mono);font-size:26px;font-weight:600;padding:5px 14px;border-radius:10px;background:var(--felt-900);border:1px solid var(--line);min-width:104px;text-align:center;position:relative;overflow:hidden;flex:none}
.clock .bar{position:absolute;left:0;bottom:0;height:3px;background:var(--acc)}
.clock.active{color:var(--brass-hi);border-color:var(--acc);box-shadow:0 0 14px rgba(230,168,60,.15)}
.clock.urgent{color:var(--red);border-color:var(--red);animation:urg .9s infinite}
@keyframes urg{50%{box-shadow:0 0 16px rgba(255,98,87,.5)}}
.clock.flag{color:var(--red)}
.think{font-size:10.5px;font-family:var(--mono);color:var(--blue);animation:pulse 1.2s infinite}
.board-frame{position:relative;width:min(100%,660px,calc(100vh - 330px));min-width:280px;border:10px solid var(--frame);border-radius:8px;box-shadow:0 0 0 1px var(--brass-deep),0 24px 60px rgba(0,0,0,.55);background:var(--frame)}
.board{position:relative;width:100%;aspect-ratio:1;touch-action:none;user-select:none;border-radius:2px;overflow:hidden}
.squares{position:absolute;inset:0;display:grid;grid-template-columns:repeat(8,1fr);grid-template-rows:repeat(8,1fr)}
.sq{position:relative}
.sq.l{background:var(--sq-l)}.sq.d{background:var(--sq-d)}
.sq.l::before,.sq.d::before{content:'';position:absolute;inset:0;pointer-events:none;opacity:0;transition:opacity .12s}
.sq.hl::before{opacity:1;background:rgba(230,168,60,.34)}
.sq.sel::before{opacity:1;background:rgba(255,207,125,.4);box-shadow:inset 0 0 0 3px var(--brass-hi)}
.sq.hov::before{opacity:1;box-shadow:inset 0 0 0 3px rgba(242,234,214,.75)}
.sq.check::before{opacity:1;background:radial-gradient(circle,rgba(255,60,50,.75),rgba(255,60,50,.15) 70%);animation:urg 1s infinite}
.sq.dot::after{content:'';position:absolute;left:50%;top:50%;width:27%;height:27%;transform:translate(-50%,-50%);border-radius:50%;background:rgba(20,16,8,.3)}
.sq.ring::after{content:'';position:absolute;inset:4%;border-radius:50%;border:4px solid rgba(180,50,35,.55)}
.sq .co{position:absolute;font-family:var(--mono);font-size:10px;font-weight:600;pointer-events:none;opacity:.85}
.sq.l .co{color:#7a5c33}.sq.d .co{color:#e8d9b0}
.sq .co.f{right:3px;bottom:1px}.sq .co.r{left:3px;top:1px}
.board.enter .sq{animation:sqin .4s both;animation-delay:calc(var(--i)*5ms)}
@keyframes sqin{from{opacity:0}}
.pieces{position:absolute;inset:0;pointer-events:none}
.piece{position:absolute;width:12.5%;height:12.5%;display:grid;place-items:center;font-family:var(--glyph);font-size:var(--pf);line-height:1;transition:left .17s cubic-bezier(.3,.8,.4,1),top .17s cubic-bezier(.3,.8,.4,1),opacity .15s;will-change:left,top;animation:pop .25s both}
.piece.pw{color:#f6eed9;text-shadow:0 2px 3px rgba(0,0,0,.5),1px 0 0 #4a3417,-1px 0 0 #4a3417,0 1px 0 #4a3417,0 -1px 0 #4a3417,1px 1px 0 #4a3417,-1px -1px 0 #4a3417}
.piece.pb{color:#241a10;text-shadow:0 2px 3px rgba(0,0,0,.45),0 0 2px rgba(255,215,150,.45)}
.piece.dim{opacity:.3}
.piece.gone{opacity:0;transform:scale(.4);transition:.18s}
.piece.ghost{position:fixed;z-index:90;pointer-events:none;transition:none;filter:drop-shadow(0 8px 12px rgba(0,0,0,.6));transform:scale(1.12)}
.fx{position:absolute;inset:0;pointer-events:none;overflow:visible}
.spark{position:absolute;width:7px;height:7px;border-radius:50%;animation:spark .65s cubic-bezier(.1,.7,.4,1) forwards}
@keyframes spark{to{transform:translate(var(--tx),var(--ty)) scale(.1);opacity:0}}
.flashring{position:absolute;border-radius:50%;border:3px solid var(--ember);animation:ringout .5s forwards}
@keyframes ringout{from{transform:scale(.2);opacity:1}to{transform:scale(2.4);opacity:0}}
.board.shake{animation:shake .3s}
@keyframes shake{20%{transform:translate(-4px,2px)}40%{transform:translate(4px,-2px)}60%{transform:translate(-3px,-2px)}80%{transform:translate(2px,2px)}}
.promo{position:absolute;z-index:20;display:flex;flex-direction:column;background:var(--felt-850);border:1px solid var(--brass);border-radius:10px;box-shadow:0 10px 30px rgba(0,0,0,.6);overflow:hidden}
.promo button{width:100%;aspect-ratio:1;background:none;border:0;font-family:var(--glyph);font-size:calc(var(--pf)*.82);display:grid;place-items:center}
.promo button:hover{background:var(--felt-700)}
.promo .pw{color:#f6eed9;text-shadow:0 0 2px #3a2c14}.promo .pb{color:#241a10;text-shadow:0 0 2px rgba(255,215,150,.5)}
.reviewbar{position:absolute;top:8px;left:50%;transform:translateX(-50%);z-index:15;display:none;align-items:center;gap:10px;background:rgba(6,15,10,.9);border:1px solid var(--brass-deep);border-radius:99px;padding:6px 8px 6px 14px;font-family:var(--mono);font-size:11.5px;color:var(--brass-hi);backdrop-filter:blur(6px);white-space:nowrap}
.reviewbar.on{display:flex}
.wait-overlay{position:absolute;inset:0;z-index:14;display:none;place-items:center;background:rgba(6,15,10,.72);backdrop-filter:blur(4px)}
.wait-overlay.on{display:grid}
.wait-card{text-align:center;padding:26px;max-width:320px}
.wait-card .gl{font-family:var(--glyph);font-size:52px;color:var(--brass-hi);animation:pulse 2s infinite}
.wait-card h4{font-family:var(--disp);font-size:21px;margin:8px 0 4px}
.wait-card p{color:var(--ivory-dim);font-size:13px;margin-bottom:14px}
.controls{display:flex;gap:8px;flex-wrap:wrap;width:100%;max-width:660px;align-items:center}
.controls select{width:auto;padding:7px 30px 7px 11px;font-size:12.5px}
.controls .sp{flex:1}
.side{display:flex;flex-direction:column;gap:14px;min-width:0}
.status-strip{display:flex;gap:7px;flex-wrap:wrap;align-items:center}
.moveslist{max-height:250px;overflow-y:auto;padding:8px 10px;font-family:var(--mono);font-size:13px}
.mvrow{display:grid;grid-template-columns:34px 1fr 1fr;gap:4px;padding:2px 4px;border-radius:6px}
.mvrow:nth-child(odd){background:rgba(255,255,255,.02)}
.mvrow .n{color:var(--muted);font-size:11.5px;padding-top:3px}
.mvrow button{background:none;border:0;color:var(--ivory);font-family:var(--mono);font-size:13px;text-align:left;padding:3px 7px;border-radius:6px}
.mvrow button:hover{background:var(--felt-700)}
.mvrow button.cur{background:var(--brass);color:#241c12;font-weight:600}
.gamechat{display:flex;flex-direction:column;height:290px}
.resultbar{display:none;padding:13px 16px;border-bottom:1px solid var(--line-soft);background:linear-gradient(90deg,rgba(230,168,60,.08),transparent)}
.resultbar.on{display:block}
.resultbar b{font-family:var(--disp);font-size:17px}
.resultbar .d{font-size:12px;color:var(--ivory-dim);margin-top:2px}
.drawbar{display:none;align-items:center;gap:8px;padding:10px 14px;background:rgba(93,178,255,.08);border-bottom:1px solid rgba(93,178,255,.3);font-size:13px}
.drawbar.on{display:flex}
/* ── ranks ── */
.podium{display:grid;grid-template-columns:repeat(3,1fr);gap:14px;margin:18px 0}
.pod{position:relative;text-align:center;padding:22px 14px 18px;border-radius:15px;background:linear-gradient(170deg,var(--felt-850),var(--felt-900));border:1px solid var(--line)}
.pod .medal{font-family:var(--glyph);font-size:34px}
.pod.p1{border-color:var(--brass);box-shadow:0 0 30px rgba(230,168,60,.15)}
.pod.p1 .medal{color:var(--brass-hi)}
.pod.p2 .medal{color:#c9d3dc}
.pod.p3 .medal{color:#c98d5a}
.pod b{display:block;font-family:var(--disp);font-size:18px;margin-top:6px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.pod .r{font-family:var(--mono);font-size:24px;color:var(--brass-hi);font-weight:600}
.pod .wl{font-family:var(--mono);font-size:11px;color:var(--muted);margin-top:3px}
.ranktable{width:100%;border-collapse:collapse;font-size:13.5px}
.ranktable th{font-family:var(--mono);font-size:10.5px;text-transform:uppercase;letter-spacing:.12em;color:var(--muted);text-align:left;padding:9px 12px;border-bottom:1px solid var(--line)}
.ranktable td{padding:9px 12px;border-bottom:1px solid var(--line-soft)}
.ranktable tr.me td{background:rgba(230,168,60,.08)}
.ranktable tr:hover td{background:rgba(255,255,255,.02)}
.ranktable .num{font-family:var(--mono)}
.ranktable .rk{color:var(--brass-hi);font-weight:600}
.ranks-grid{display:grid;grid-template-columns:1fr 380px;gap:16px;align-items:start}
/* ── api ── */
.api-wrap{max-width:980px;margin:0 auto}
.api-wrap h2{font-family:var(--disp);font-size:34px;margin-bottom:6px}
.api-wrap .sub{color:var(--ivory-dim);margin-bottom:20px}
.endpoint{display:grid;grid-template-columns:64px 190px 1fr;gap:12px;padding:10px 14px;border-bottom:1px solid var(--line-soft);font-size:13px;align-items:baseline}
.endpoint:last-child{border-bottom:0}
.endpoint .m{font-family:var(--mono);font-size:10.5px;font-weight:600;padding:2px 8px;border-radius:6px;text-align:center}
.endpoint .m.get{color:var(--blue);background:rgba(93,178,255,.12)}
.endpoint .m.post{color:var(--green);background:rgba(126,222,131,.12)}
.endpoint code{font-family:var(--mono);color:var(--brass-hi);font-size:12.5px}
.endpoint .p{color:var(--ivory-dim)}
.endpoint .p em{color:var(--muted);font-style:normal;font-family:var(--mono);font-size:11.5px}
pre.code{background:#08130d;border:1px solid var(--line-soft);border-radius:12px;padding:16px;font-family:var(--mono);font-size:12.5px;line-height:1.6;overflow-x:auto;color:#cfe3c9;position:relative}
pre.code .k{color:var(--brass-hi)}pre.code .s{color:var(--green)}pre.code .c{color:var(--muted)}
.copybtn{position:absolute;top:9px;right:9px;background:var(--felt-800);border:1px solid var(--line);color:var(--ivory-dim);border-radius:8px;padding:4px 10px;font-size:11px;font-family:var(--mono)}
.copybtn:hover{color:var(--brass-hi);border-color:var(--brass-deep)}
/* ── overlays ── */
.scrim{position:fixed;inset:0;z-index:80;background:rgba(4,10,7,.72);backdrop-filter:blur(6px);display:none;place-items:center;padding:20px}
.scrim.on{display:grid}
.modal{width:min(480px,100%);background:linear-gradient(170deg,var(--felt-850),var(--felt-900));border:1px solid var(--brass-deep);border-radius:18px;box-shadow:0 30px 80px rgba(0,0,0,.7);padding:26px;animation:modalin .3s cubic-bezier(.2,.8,.3,1.1);max-height:88vh;overflow-y:auto;position:relative}
@keyframes modalin{from{opacity:0;transform:translateY(22px) scale(.96)}}
.modal h3{font-family:var(--disp);font-size:24px;margin-bottom:4px}
.modal .sub{color:var(--muted);font-size:13px;margin-bottom:16px}
.modal .x{position:absolute;top:14px;right:14px;background:none;border:0;color:var(--muted);font-size:20px;width:32px;height:32px}
.modal .x:hover{color:var(--ivory)}
.field{margin-bottom:13px}
.verdict{font-family:var(--disp);font-size:38px;font-weight:700;line-height:1.1}
.verdict.win{color:var(--brass-hi)}.verdict.lose{color:var(--red)}.verdict.draw{color:var(--ivory)}
.deltas{display:flex;gap:9px;margin:15px 0;flex-wrap:wrap}
.delta{font-family:var(--mono);font-size:14px;font-weight:600;padding:7px 14px;border-radius:10px;border:1px solid var(--line);background:var(--felt-900)}
.delta.up{color:var(--green);border-color:rgba(126,222,131,.4)}
.delta.down{color:var(--red);border-color:rgba(255,98,87,.4)}
.confetti{position:absolute;inset:0;pointer-events:none;overflow:hidden;border-radius:18px}
.conf{position:absolute;width:8px;height:12px;top:38%;left:50%;animation:conf 1.2s cubic-bezier(.2,.6,.4,1) forwards}
@keyframes conf{to{transform:translate(var(--tx),var(--ty)) rotate(var(--rot));opacity:0}}
.drawer{position:fixed;top:0;right:-420px;width:min(400px,100vw);height:100vh;z-index:85;background:var(--felt-900);border-left:1px solid var(--line);box-shadow:-20px 0 60px rgba(0,0,0,.5);transition:right .3s cubic-bezier(.2,.8,.3,1);display:flex;flex-direction:column}
.drawer.on{right:0}
.drawer-h{display:flex;align-items:center;gap:12px;padding:18px;border-bottom:1px solid var(--line-soft)}
.drawer-h .avatar{width:44px;height:44px;font-size:21px}
.drawer-h b{font-family:var(--disp);font-size:19px;display:block}
.drawer-h small{color:var(--muted);font-family:var(--mono);font-size:11px}
.drawer-b{flex:1;overflow-y:auto;padding:16px 18px;display:flex;flex-direction:column;gap:16px}
.statgrid{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}
.statcell{background:var(--felt-850);border:1px solid var(--line);border-radius:11px;padding:9px;text-align:center}
.statcell b{font-family:var(--mono);font-size:17px;color:var(--brass-hi);display:block}
.statcell span{font-size:9.5px;color:var(--muted);text-transform:uppercase;letter-spacing:.1em;font-family:var(--mono)}
.keybox{background:var(--felt-850);border:1px dashed var(--brass-deep);border-radius:11px;padding:12px}
.keybox .k{font-family:var(--mono);font-size:12px;word-break:break-all;color:var(--brass-hi);margin:7px 0}
.keybox p{font-size:11.5px;color:var(--muted)}
.hrow{display:flex;align-items:center;gap:9px;padding:8px 10px;border-bottom:1px solid var(--line-soft);font-size:12.5px}
.hrow:last-child{border-bottom:0}
.hrow .res{font-family:var(--mono);font-weight:600;font-size:11px}
.hrow .res.W{color:var(--green)}.hrow .res.L{color:var(--red)}.hrow .res.D{color:var(--ivory-dim)}.hrow .res.live{color:var(--blue)}
.toasts{position:fixed;top:76px;right:18px;z-index:100;display:flex;flex-direction:column;gap:9px;max-width:340px}
.toast{display:flex;gap:10px;align-items:flex-start;background:var(--felt-800);border:1px solid var(--line);border-left:3px solid var(--blue);border-radius:12px;padding:11px 14px;font-size:13px;box-shadow:0 10px 30px rgba(0,0,0,.5);animation:toastin .3s cubic-bezier(.2,.8,.3,1.1)}
.toast.success{border-left-color:var(--green)}.toast.error{border-left-color:var(--red)}.toast.gold{border-left-color:var(--brass)}
.toast.out{animation:toastout .3s forwards}
@keyframes toastin{from{opacity:0;transform:translateX(30px)}}
@keyframes toastout{to{opacity:0;transform:translateX(30px)}}
.resume{position:fixed;left:18px;bottom:18px;z-index:60;display:none;align-items:center;gap:11px;background:var(--felt-800);border:1px solid var(--brass-deep);border-radius:99px;padding:9px 18px 9px 12px;color:var(--ivory);font-size:13px;font-weight:600;box-shadow:0 10px 30px rgba(0,0,0,.5);cursor:pointer}
.resume.on{display:flex}
.resume.urgent{border-color:var(--brass);animation:pulse 1.6s infinite}
.resume .gl{font-family:var(--glyph);font-size:20px;color:var(--brass-hi)}
footer{max-width:1440px;margin:0 auto;padding:26px 20px;color:var(--muted);font-size:11.5px;font-family:var(--mono);display:flex;gap:14px;flex-wrap:wrap;border-top:1px solid var(--line-soft)}
.tabsmini{display:flex;gap:4px;margin-bottom:12px;background:var(--felt-900);border:1px solid var(--line);border-radius:10px;padding:3px}
.tabsmini button{flex:1;background:none;border:0;color:var(--muted);font-weight:600;font-size:13px;padding:7px;border-radius:7px}
.tabsmini button.on{background:var(--felt-700);color:var(--brass-hi)}
@media(max-width:1180px){.lobby-grid{grid-template-columns:320px 1fr}.chatcard{grid-column:1/-1;position:static;max-height:420px}.ranks-grid{grid-template-columns:1fr}}
@media(max-width:920px){
  .lobby-grid{grid-template-columns:1fr}
  .game-grid{grid-template-columns:1fr}
  .board-frame{width:min(100%,560px)}
  .brand small{display:none}
  .hero .wm{font-size:150px;top:-20px}
  .podium{grid-template-columns:1fr 1fr 1fr;gap:8px}
  .pod{padding:14px 8px}
  main{padding:80px 12px 50px}
  nav{padding:0 10px;gap:8px}
  .tab{padding:8px 9px;font-size:13px}
  .chip{padding:5px 9px;font-size:12px}
  .acctbtn .name{display:none}
  .acctbtn{padding:5px}
}
@media(max-width:560px){
  .clock{font-size:19px;min-width:84px;padding:4px 9px}
  .hero h2{font-size:32px}
  .tcchips{grid-template-columns:repeat(3,1fr)}
  .endpoint{grid-template-columns:52px 1fr;grid-template-rows:auto auto}
  .endpoint .p{grid-column:1/-1}
  .brand h1{font-size:15px}
  .stat b{font-size:16px}
}
@media(prefers-reduced-motion:reduce){*,*::before,*::after{animation-duration:.01ms!important;transition-duration:.01ms!important}}
</style>
</head>
<body data-view="lobby" data-board="standard">
<div class="bg"></div><div class="lamp a"></div><div class="lamp b"></div><div class="grain"></div>

<nav>
  <div class="brand" id="brand">
    <div class="mark">♞</div>
    <div><h1>GAMBIT HALL</h1><small>live chess · est. 2026</small></div>
  </div>
  <div class="tabs">
    <button class="tab on" data-v="lobby">Lobby</button>
    <button class="tab" data-v="game" id="tab-game" style="display:none">Table<span class="dot" id="tab-dot" style="display:none"></span></button>
    <button class="tab" data-v="ranks">Ranks</button>
    <button class="tab" data-v="api">API</button>
  </div>
  <div class="nav-right">
    <div class="chip coin" id="chip-credits" title="Your EVOTE balance — wager at tables"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="4"/></svg><span>—</span></div>
    <div class="chip rate" id="chip-rating" title="Your ladder rating"><span class="gl">♔</span><span>—</span></div>
    <button class="iconbtn" id="btn-sound" title="Sound on/off" aria-pressed="true"></button>
    <button class="acctbtn" id="btn-account"><span class="avatar" id="nav-av">?</span><span class="name" id="nav-name">…</span></button>
  </div>
</nav>

<main>
<!-- ═══ LOBBY ═══ -->
<section class="view on" id="view-lobby">
  <div class="hero reveal" style="--d:0">
    <div class="wm">♞</div>
    <h2>The hall is <em>open.</em></h2>
    <p>Classical, Atomic &amp; Suicide chess · rated ladders · EVOTE wagers · spectators welcome. Take a seat — the clock is patient, the house regulars are not.</p>
    <div class="statrow">
      <div class="stat"><span class="live-dot"></span><b id="st-online">0</b><span>in the hall</span></div>
      <div class="stat"><b id="st-live">0</b><span>tables in play</span></div>
      <div class="stat"><b id="st-moves">0</b><span>moves today</span></div>
    </div>
    <div class="welcome" id="welcome" style="display:none">
      <span>You're playing as <b id="welcome-name"></b>. Claim a name &amp; password to keep this ladder spot — or save your login key from the account panel.</span>
      <button class="btn pri sm" id="welcome-claim">Claim</button>
      <button class="x" id="welcome-x" title="Dismiss">✕</button>
    </div>
  </div>
  <div class="lobby-grid">
    <div class="col">
      <div class="card reveal" style="--d:1">
        <div class="card-h"><h3>Set a table</h3><span class="meta">your rules</span></div>
        <div class="card-b" style="display:flex;flex-direction:column;gap:14px">
          <div><span class="lbl">Opponent</span>
            <div class="seg" id="seg-opp"><button data-o="human" class="on">Human pool</button><button data-o="ai">Computer</button></div>
            <div id="ai-level-row" style="display:none;margin-top:8px"><select id="sel-level"><option value="1">Casual engine · depth 1</option><option value="2" selected>Club engine · depth 2</option><option value="3">Master engine · depth 3</option></select></div>
          </div>
          <div><span class="lbl">Variant</span>
            <div class="vcards" id="vcards">
              <button class="vcard standard on" data-v="standard"><span class="vi">♞</span><span><b>Standard</b><small>Classical chess. Checkmate the king.</small></span></button>
              <button class="vcard atomic" data-v="atomic"><span class="vi">☢&#xFE0E;</span><span><b>Atomic</b><small>Every capture detonates. Blast the enemy king.</small></span></button>
              <button class="vcard antichess" data-v="antichess"><span class="vi">☠&#xFE0E;</span><span><b>Suicide</b><small>Captures compulsory. Lose everything to win.</small></span></button>
            </div>
          </div>
          <div><span class="lbl">Clock</span><div class="tcchips" id="tcchips"></div></div>
          <div><span class="lbl">Your side</span>
            <div class="seg" id="seg-side"><button data-s="w"><span class="gl">♔</span>White</button><button data-s="random" class="on">Random</button><button data-s="b"><span class="gl">♚</span>Black</button></div>
          </div>
          <div>
            <div class="switchrow"><span><span class="t">Rated</span><br><span class="s">Elo ladder · K 40 provisional</span></span><span class="switch on" id="sw-rated" role="switch" aria-checked="true" tabindex="0"></span></div>
            <div class="switchrow"><span><span class="t">Private table</span><br><span class="s">Unlisted · join by invite link only</span></span><span class="switch" id="sw-priv" role="switch" aria-checked="false" tabindex="0"></span></div>
          </div>
          <div><span class="lbl">Wager · EVOTE</span>
            <div class="wagerrow">
              <div class="stepper"><button id="w-minus">−</button><input type="number" id="w-input" value="0" min="0" max="100" step="0.1"><button id="w-plus">+</button></div>
              <div class="wpresets" id="wpresets"></div>
            </div>
            <div class="hintline" id="w-hint">Winner takes the pot. Draws refund.</div>
          </div>
          <button class="btn pri big" id="btn-create">Open challenge</button>
        </div>
      </div>
    </div>
    <div class="col">
      <div class="card reveal" style="--d:2">
        <div class="card-h"><h3>Open tables</h3><span class="meta" id="open-count"></span></div>
        <div id="open-list"><div class="empty">Setting the tables…</div></div>
      </div>
      <div class="card reveal" style="--d:3">
        <div class="card-h"><h3>Tables in play</h3><span class="meta">watch live</span></div>
        <div id="live-list"><div class="empty">…</div></div>
      </div>
      <div class="card reveal" style="--d:4">
        <div class="card-h"><h3>Recent verdicts</h3><span class="meta">winners &amp; losers</span></div>
        <div id="feed-list"><div class="empty">…</div></div>
      </div>
    </div>
    <div class="col">
      <div class="card chatcard reveal" style="--d:2">
        <div class="card-h"><h3>Hall chat</h3><span class="meta">everyone</span></div>
        <div class="online-strip" id="online-strip"></div>
        <div class="chatlist" id="lobby-chat"></div>
        <div class="chat-in"><input type="text" id="lobby-input" maxlength="300" placeholder="Say something to the hall…" autocomplete="off"><button id="lobby-send" title="Send"></button></div>
      </div>
    </div>
  </div>
</section>

<!-- ═══ GAME ═══ -->
<section class="view" id="view-game">
  <div class="game-grid">
    <div class="board-col reveal" style="--d:0">
      <div class="pcard" id="pc-top">
        <span class="avatar" id="top-av">?</span>
        <div class="pinfo"><b><span class="nm" id="top-name">Waiting…</span><span id="top-tags"></span></b><div class="tray" id="top-tray"></div></div>
        <span class="think" id="top-think" style="display:none">thinking…</span>
        <div class="clock" id="top-clock"><span>∞</span><span class="bar" style="width:100%"></span></div>
      </div>
      <div class="board-frame">
        <div class="board" id="board">
          <div class="squares" id="squares"></div>
          <div class="pieces" id="pieces"></div>
          <div class="fx" id="fx"></div>
          <div class="reviewbar" id="reviewbar"><span id="review-txt">Reviewing</span><button class="btn pri sm" id="btn-live">Live</button></div>
          <div class="wait-overlay" id="wait-overlay"><div class="wait-card">
            <div class="gl">♞</div><h4>Table set</h4><p id="wait-sub">Waiting for a challenger…</p>
            <div style="display:flex;gap:8px;justify-content:center;flex-wrap:wrap">
              <button class="btn ghost sm" id="wait-copy">Copy invite link</button>
              <button class="btn danger sm" id="wait-cancel">Cancel table</button>
            </div>
          </div></div>
        </div>
      </div>
      <div class="pcard" id="pc-bot">
        <span class="avatar" id="bot-av">?</span>
        <div class="pinfo"><b><span class="nm" id="bot-name">You</span><span id="bot-tags"></span></b><div class="tray" id="bot-tray"></div></div>
        <span class="think" id="bot-think" style="display:none">thinking…</span>
        <div class="clock" id="bot-clock"><span>∞</span><span class="bar" style="width:100%"></span></div>
      </div>
      <div class="controls">
        <button class="btn ghost sm" id="btn-flip" title="Flip board (F)">⇅ Flip</button>
        <select id="sel-theme" title="Board theme"><option value="auto">Theme · auto</option><option value="standard">Walnut</option><option value="atomic">Ember</option><option value="antichess">Plum</option><option value="midnight">Midnight</option></select>
        <button class="btn ghost sm" id="btn-share">Invite link</button>
        <span class="sp"></span>
        <button class="btn ghost sm" id="btn-draw">½ Draw</button>
        <button class="btn danger sm" id="btn-abort" style="display:none">Abort</button>
        <button class="btn pri sm" id="btn-claimwin" style="display:none" title="Your opponent has not moved for 24 hours">Claim win</button>
        <button class="btn danger sm" id="btn-resign">⚑ Resign</button>
        <button class="btn ghost sm" id="btn-leave">Leave</button>
      </div>
    </div>
    <div class="side">
      <div class="status-strip reveal" style="--d:1" id="status-strip"></div>
      <div class="card reveal" style="--d:2">
        <div class="resultbar" id="resultbar"><b id="rb-title"></b><div class="d" id="rb-sub"></div><div style="margin-top:9px;display:flex;gap:8px"><button class="btn pri sm" id="rb-rematch">Rematch</button><button class="btn ghost sm" id="rb-lobby">Lobby</button></div></div>
        <div class="drawbar" id="drawbar"><span id="draw-txt">Draw offered</span><span style="flex:1"></span><button class="btn success sm" id="draw-yes">Accept</button><button class="btn ghost sm" id="draw-no">Decline</button></div>
        <div class="card-h"><h3>Moves</h3><span class="meta" id="moves-meta"></span><button class="btn ghost sm" id="btn-pgn" style="margin-left:8px" title="Copy PGN">PGN</button></div>
        <div class="moveslist" id="moveslist"><div class="empty">No moves yet — White to open.</div></div>
      </div>
      <div class="card gamechat reveal" style="--d:3">
        <div class="card-h"><h3>Table chat</h3><span class="meta" id="spec-meta"></span></div>
        <div class="chatlist" id="game-chat" style="min-height:80px"></div>
        <div class="quickrow" id="quickrow"></div>
        <div class="chat-in"><input type="text" id="game-input" maxlength="300" placeholder="Talk at the table…" autocomplete="off"><button id="game-send" title="Send"></button></div>
      </div>
    </div>
  </div>
</section>

<!-- ═══ RANKS ═══ -->
<section class="view" id="view-ranks">
  <div class="reveal" style="--d:0"><h2 style="font-family:var(--disp);font-size:clamp(30px,4vw,46px)">Hall of <em style="color:var(--brass-hi)">Ranks</em></h2>
  <p style="color:var(--ivory-dim);margin-top:4px">The ladder never sleeps. <span id="my-rank-line" style="font-family:var(--mono);color:var(--brass-hi)"></span></p></div>
  <div class="podium reveal" style="--d:1" id="podium"></div>
  <div class="ranks-grid">
    <div class="card reveal" style="--d:2"><div class="card-h"><h3>Ladder</h3><span class="meta">top 25 · all variants</span></div>
      <div style="overflow-x:auto"><table class="ranktable"><thead><tr><th>#</th><th>Player</th><th>Rating</th><th>W / L / D</th><th>Games</th></tr></thead><tbody id="rank-body"></tbody></table></div>
    </div>
    <div class="card reveal" style="--d:3"><div class="card-h"><h3>Recent verdicts</h3><span class="meta">last 20</span></div><div id="ranks-feed"></div></div>
  </div>
</section>

<!-- ═══ API ═══ -->
<section class="view" id="view-api">
  <div class="api-wrap">
    <div class="reveal" style="--d:0"><h2>Wire <em style="color:var(--brass-hi)">protocol</em></h2>
    <p class="sub">Every UI action is a JSON endpoint — a C++ (or any) client can play here today. Poll <code style="font-family:var(--mono);color:var(--brass-hi)">?api=game</code> every second; the server hands you the legal move list on your turn, so no client-side rules engine is required.</p></div>
    <div class="card reveal" style="--d:1"><div class="card-h"><h3>Authentication</h3></div><div class="card-b" style="font-size:13.5px;color:var(--ivory-dim)">
      Browser sessions use an AES-256-GCM encrypted cookie. Native clients send the account's <b style="color:var(--brass-hi)">login key</b> (Account panel → Login key) as a bearer token — no CSRF header needed:<br>
      <code style="font-family:var(--mono);color:var(--green)">Authorization: Bearer &lt;your 48-char login key&gt;</code><br>
      If your SAPI strips that header (some CGI setups do), send <code style="font-family:var(--mono);color:var(--green)">X-Login-Key: &lt;key&gt;</code> instead — it is accepted everywhere.<br><br>
      Squares are indexed <code style="font-family:var(--mono)">0 = a8 … 63 = h1</code>, or send algebraic strings like <code style="font-family:var(--mono)">"e2"</code>. Errors return <code style="font-family:var(--mono)">{"ok":false,"error":"…"}</code>. Variants: <code style="font-family:var(--mono)">standard · atomic · antichess</code> (suicide rules: compulsory captures, lose all pieces or get stalemated to win). Clocks: <code style="font-family:var(--mono)">base</code> and <code style="font-family:var(--mono)">inc</code> are seconds.
    </div></div>
    <div class="card reveal" style="--d:2;margin-top:16px"><div class="card-h"><h3>Endpoints</h3><span class="meta">index.php?api=…</span></div>
      <div id="endpoints"></div>
    </div>
    <div class="reveal" style="--d:3;margin-top:16px">
      <span class="lbl">C++ sketch · libcurl</span>
      <pre class="code" id="cpp-code"><button class="copybtn" data-copy="cpp-code">copy</button><span class="c">// g++ -std=c++17 client.cpp -lcurl -o gambit</span>
<span class="k">#include</span> <span class="s">&lt;curl/curl.h&gt;</span>
<span class="k">#include</span> <span class="s">&lt;string&gt;</span>
<span class="k">#include</span> <span class="s">&lt;iostream&gt;</span>

<span class="k">static</span> size_t sink(<span class="k">char</span>* p, size_t s, size_t n, std::string* out){ out-&gt;append(p, s*n); <span class="k">return</span> s*n; }

std::string call(<span class="k">const</span> std::string&amp; api, <span class="k">const</span> std::string&amp; json, <span class="k">const</span> std::string&amp; key){
  CURL* c = curl_easy_init(); std::string resp;
  std::string url = <span class="s">"http://localhost:8000/index.php?api="</span> + api;
  curl_slist* h = nullptr;
  h = curl_slist_append(h, <span class="s">"Content-Type: application/json"</span>);
  h = curl_slist_append(h, (<span class="s">"Authorization: Bearer "</span> + key).c_str());
  curl_easy_setopt(c, CURLOPT_URL, url.c_str());
  curl_easy_setopt(c, CURLOPT_HTTPHEADER, h);
  curl_easy_setopt(c, CURLOPT_POSTFIELDS, json.c_str());   <span class="c">// POST</span>
  curl_easy_setopt(c, CURLOPT_WRITEFUNCTION, sink);
  curl_easy_setopt(c, CURLOPT_WRITEDATA, &amp;resp);
  curl_easy_perform(c); curl_slist_free_all(h); curl_easy_cleanup(c);
  <span class="k">return</span> resp;  <span class="c">// parse with nlohmann/json</span>
}

<span class="k">int</span> main(){
  std::string key = <span class="s">"PASTE_YOUR_LOGIN_KEY"</span>;
  <span class="c">// play a move — algebraic squares accepted:</span>
  std::cout &lt;&lt; call(<span class="s">"move"</span>, <span class="s">R"({"id":1,"f":"e2","t":"e4","ply":0})"</span>, key);
  <span class="c">// then poll: GET ?api=game&amp;id=1&amp;have=&lt;ply count&gt; with the bearer header.</span>
}</pre>
    </div>
    <div class="reveal" style="--d:4;margin-top:16px">
      <span class="lbl">Example · game state (trimmed)</span>
      <pre class="code" id="json-code"><button class="copybtn" data-copy="json-code">copy</button>{ <span class="k">"ok"</span>:true, <span class="k">"id"</span>:1, <span class="k">"variant"</span>:<span class="s">"atomic"</span>, <span class="k">"status"</span>:<span class="s">"active"</span>,
  <span class="k">"turn"</span>:<span class="s">"w"</span>, <span class="k">"board"</span>:<span class="s">"rnbqkbnrpppppppp................................PPPPPPPPRNBQKBNR"</span>,
  <span class="k">"legal"</span>:[{<span class="k">"f"</span>:52,<span class="k">"t"</span>:44,<span class="k">"p"</span>:<span class="s">""</span>}, …],   <span class="c">// only on your turn</span>
  <span class="k">"moves"</span>:[{<span class="k">"f"</span>:52,<span class="k">"t"</span>:36,<span class="k">"san"</span>:<span class="s">"e4"</span>,<span class="k">"b"</span>:<span class="s">"…64 chars…"</span>,<span class="k">"cap"</span>:[],<span class="k">"exp"</span>:[],<span class="k">"ck"</span>:-1}],
  <span class="k">"cw"</span>:298400, <span class="k">"cb"</span>:300000, <span class="k">"wager"</span>:100, <span class="k">"specs"</span>:3, <span class="k">"chat"</span>:[…] }</pre>
    </div>
  </div>
</section>
</main>

<footer><span>GAMBIT HALL</span><span>PHP · SQLite · encrypted sessions</span><span>wagers in real EVOTE</span><span>house regulars keep the tables warm</span><span>sound: synthesized, nothing downloaded</span></footer>

<!-- overlays -->
<div class="scrim" id="scrim-auth"><div class="modal">
  <button class="x" data-close>✕</button><h3>Return to your seat</h3><p class="sub">Sign in with a claimed account, or paste a login key from any device.</p>
  <div class="tabsmini" id="auth-tabs"><button data-t="pass" class="on">Password</button><button data-t="key">Login key</button></div>
  <div id="auth-pass">
    <div class="field"><span class="lbl">Username</span><input type="text" id="login-name" maxlength="18"></div>
    <div class="field"><span class="lbl">Password</span><input type="password" id="login-pass"></div>
    <button class="btn pri big" id="btn-login">Sign in</button>
  </div>
  <div id="auth-key" style="display:none">
    <div class="field"><span class="lbl">Login key</span><input type="text" id="login-key" placeholder="48-character key" style="font-family:var(--mono)"></div>
    <button class="btn pri big" id="btn-keylogin">Restore account</button>
    <p class="hintline">Restores your rating, EVOTE balance and any live game on this device.</p>
  </div>
</div></div>

<div class="scrim" id="scrim-invite"><div class="modal">
  <button class="x" data-close>✕</button><h3>Invite link</h3><p class="sub" id="invite-sub">Anyone with this link takes the open seat — or watches if the table is full. Private tables stay out of the lobby.</p>
  <div class="field"><input type="text" id="invite-url" readonly style="font-family:var(--mono);font-size:12.5px"></div>
  <button class="btn pri big" id="invite-copy">Copy link</button>
</div></div>

<div class="scrim" id="scrim-result"><div class="modal" style="text-align:center">
  <div class="confetti" id="confetti"></div>
  <div style="font-family:var(--glyph);font-size:46px;color:var(--brass-hi)" id="res-glyph">♔</div>
  <div class="verdict" id="res-title">Checkmate</div>
  <p class="sub" id="res-sub" style="margin-top:6px"></p>
  <div class="deltas" id="res-deltas" style="justify-content:center"></div>
  <div style="display:flex;gap:9px;justify-content:center;flex-wrap:wrap">
    <button class="btn pri" id="res-rematch">Rematch</button>
    <button class="btn ghost" id="res-review">Review board</button>
    <button class="btn ghost" id="res-lobby">Back to hall</button>
  </div>
</div></div>

<div class="drawer" id="drawer">
  <div class="drawer-h"><span class="avatar" id="dr-av">?</span><div style="min-width:0;flex:1"><b id="dr-name">…</b><small id="dr-since"></small></div><button class="iconbtn" id="dr-close" title="Close">✕</button></div>
  <div class="drawer-b">
    <div class="statgrid" id="dr-stats"></div>
    <div id="dr-claim">
      <span class="lbl">Claim this account</span>
      <div class="field"><input type="text" id="claim-name" placeholder="Username (3–18)" maxlength="18"></div>
      <div class="field"><input type="password" id="claim-pass" placeholder="Password (6+)"></div>
      <button class="btn pri big" id="btn-claim">Claim name &amp; password</button>
    </div>
    <div class="keybox">
      <span class="lbl" style="margin:0">Login key · any device</span>
      <div class="k" id="dr-key">••••••••••••••••••••••••</div>
      <div style="display:flex;gap:7px;margin-bottom:7px"><button class="btn ghost sm" id="key-reveal">Reveal</button><button class="btn ghost sm" id="key-copy">Copy key</button></div>
      <p>Keep this secret. It restores your rating, EVOTE balance and live game anywhere — and authenticates native API clients.</p>
    </div>
    <div class="keybox" id="ev-box">
      <span class="lbl" style="margin:0">EVOTE wallet</span>
      <p id="ev-state" style="margin:4px 0 8px"></p>
      <div id="ev-forms">
        <span class="lbl">Deposit</span>
        <div class="field"><textarea id="ev-dep" rows="3" placeholder="Paste a voucher or signed transfer lines made out to the site address" style="width:100%;resize:vertical;font-family:var(--mono);font-size:12px"></textarea></div>
        <div style="display:flex;gap:7px;margin-bottom:10px"><button class="btn success sm" id="ev-dep-btn">Deposit</button><button class="btn ghost sm" id="ev-copy-site">Copy site address</button></div>
        <span class="lbl">Withdraw (whole EVOTE)</span>
        <div class="field"><input type="text" id="ev-to" placeholder="Your EVOTE address"></div>
        <div style="display:flex;gap:7px"><input type="number" id="ev-w" min="1" step="1" placeholder="EVOTE" style="width:100px"><button class="btn ghost sm" id="ev-wd-btn">Withdraw</button></div>
      </div>
    </div>
    <div><span class="lbl">My tables</span><div id="dr-games"><div class="empty">Loading…</div></div></div>
    <div><span class="lbl">EVOTE history</span><div id="dr-ledger"></div></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <button class="btn ghost sm" id="btn-open-auth">Sign in to another account</button>
      <button class="btn danger sm" id="btn-logout">Sign out</button>
    </div>
    <p class="hintline" id="dr-ip"></p>
  </div>
</div>

<div class="toasts" id="toasts"></div>
<button class="resume" id="resume"><span class="gl">♟</span><span id="resume-txt">Live game</span></button>

<script>
'use strict';
/* ═════════ helpers & state ═════════ */
const API=location.pathname+'?api=';
const $=id=>document.getElementById(id);
const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const fmtN=n=>Number(n||0).toLocaleString('en-US');
const GLYPH={K:'♚',Q:'♛',R:'♜',B:'♝',N:'♞',P:'♟'};
const VAL={p:1,n:3,b:3,r:5,q:9,k:0};
const VMETA={standard:{name:'Standard',icon:'♞'},atomic:{name:'Atomic',icon:'☢\uFE0E'},antichess:{name:'Suicide',icon:'☠\uFE0E'}};
const TCS=[[0,0,'∞','Untimed'],[60,0,'1+0','Bullet'],[180,2,'3+2','Blitz'],[300,0,'5+0','Blitz'],[600,0,'10+0','Rapid'],[900,10,'15+10','Classical']];
const REASONS={checkmate:'Checkmate',explosion:'King detonated','lost-all':'All pieces surrendered',stalemate:'Stalemate',resignation:'Resignation',timeout:'Flag fell',agreement:'Draw agreed',fifty:'Fifty-move rule',repetition:'Threefold repetition',material:'Insufficient material',bare:'Bare kings',abort:'Aborted',cancelled:'Cancelled'};
const S={me:null,view:'lobby',game:null,gameId:null,have:0,chatSince:0,lobbyChatSince:0,legal:[],sel:-1,flip:false,review:-1,pending:false,drag:null,
  theme:localStorage.getItem('gh_theme')||'auto',sound:localStorage.getItem('gh_sound')!=='0',clock:null,resultShown:false,lastTickSec:-1,
  create:{opp:'human',level:2,variant:'standard',tc:[300,0],side:'random',rated:true,priv:false,wager:0},
  busy:{lobby:false,game:false,ranks:false},promo:null,movesRendered:0,keyRevealed:false,welcomeX:localStorage.getItem('gh_wx')==='1'};
async function api(name,data={},post=true){
  const opt={method:post?'POST':'GET',headers:{},credentials:'same-origin'};
  let url=API+name;
  if(post){opt.headers['Content-Type']='application/json';if(S.me)opt.headers['X-CSRF']=S.me.csrf;opt.body=JSON.stringify(data);}
  else{const q=new URLSearchParams(data);if([...q].length)url+='&'+q;}
  const r=await fetch(url,opt);const j=await r.json().catch(()=>({ok:false,error:'Bad response'}));
  if(!j.ok){const e=new Error(j.error||'Request failed');e.resync=j.resync;throw e;}
  return j;
}
function toast(msg,type='info',ms=4200){
  const t=document.createElement('div');t.className='toast '+type;
  const ic={info:'◈',success:'✓',error:'✕',gold:'♞'}[type]||'◈';
  t.innerHTML=`<b style="color:var(--${type==='error'?'red':type==='success'?'green':'brass'})">${ic}</b><span>${esc(msg)}</span>`;
  $('toasts').appendChild(t);setTimeout(()=>{t.classList.add('out');setTimeout(()=>t.remove(),320);},ms);
}
function ago(ts){const d=Date.now()-ts;if(d<60000)return 'just now';if(d<3600000)return Math.floor(d/60000)+'m ago';if(d<86400000)return Math.floor(d/3600000)+'h ago';return Math.floor(d/86400000)+'d ago';}
function hue(name){let h=0;for(const c of String(name))h=(h*31+c.charCodeAt(0))>>>0;return ['#e6a83c','#5db2ff','#7ede83','#d979ff','#ff7a3c','#9ad0ff','#ffd98a'][h%7];}
function avatar(el,name){el.textContent=(name||'?')[0].toUpperCase();el.style.background=hue(name);el.title=name||'';}
function fmtClock(ms,base){if(!base)return '∞';ms=Math.max(0,ms);if(ms<10000)return (ms/1000).toFixed(1);const m=Math.floor(ms/60000),s=Math.floor(ms%60000/1000);return m+':'+String(s).padStart(2,'0');}
function copyText(txt){if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(txt).then(()=>toast('Copied to clipboard','success'));}else{const ta=document.createElement('textarea');ta.value=txt;document.body.appendChild(ta);ta.select();document.execCommand('copy');ta.remove();toast('Copied to clipboard','success');}}
/* ═════════ sound ═════════ */
let AC=null,master=null;
function audio(){if(!AC){try{AC=new (window.AudioContext||window.webkitAudioContext)();master=AC.createGain();master.gain.value=.5;master.connect(AC.destination);}catch(e){}}if(AC&&AC.state==='suspended')AC.resume();}
function tone(f,d,type='sine',g=.2,delay=0,slide=0){if(!AC)return;const t=AC.currentTime+delay;const o=AC.createOscillator(),gn=AC.createGain();o.type=type;o.frequency.setValueAtTime(f,t);if(slide)o.frequency.exponentialRampToValueAtTime(Math.max(20,f+slide),t+d);gn.gain.setValueAtTime(.0001,t);gn.gain.exponentialRampToValueAtTime(g,t+.008);gn.gain.exponentialRampToValueAtTime(.0001,t+d);o.connect(gn);gn.connect(master);o.start(t);o.stop(t+d+.02);}
function noise(d,fq,g,delay=0){if(!AC)return;const t=AC.currentTime+delay;const len=AC.sampleRate*d;const buf=AC.createBuffer(1,len,AC.sampleRate);const ch=buf.getChannelData(0);for(let i=0;i<len;i++)ch[i]=Math.random()*2-1;const src=AC.createBufferSource();src.buffer=buf;const f=AC.createBiquadFilter();f.type='lowpass';f.frequency.setValueAtTime(fq,t);f.frequency.exponentialRampToValueAtTime(120,t+d);const gn=AC.createGain();gn.gain.setValueAtTime(g,t);gn.gain.exponentialRampToValueAtTime(.0001,t+d);src.connect(f);f.connect(gn);gn.connect(master);src.start(t);}
const SFX={
  move(){tone(190,.07,'triangle',.5);tone(1500,.025,'square',.05);},
  capture(){tone(120,.1,'triangle',.6);noise(.07,1100,.22);tone(320,.05,'sine',.15,.02);},
  check(){tone(880,.12,'sine',.22);tone(932,.13,'sine',.16,.07);},
  explosion(){noise(.4,700,.6);tone(75,.42,'sine',.65,0,-45);tone(200,.1,'square',.15);},
  start(){[392,494,587].forEach((f,i)=>tone(f,.16,'triangle',.22,i*.09));},
  win(){[523,659,784,1047].forEach((f,i)=>tone(f,.22,'triangle',.25,i*.11));},
  lose(){[392,330,262].forEach((f,i)=>tone(f,.3,'sine',.22,i*.16));},
  draw(){tone(440,.2,'sine',.2);tone(440,.2,'sine',.16,.22);},
  tick(){tone(1250,.02,'square',.1);},
  chat(){tone(660,.05,'sine',.1);tone(880,.04,'sine',.07,.05);},
  invalid(){tone(160,.08,'sawtooth',.12);}
};
function play(n){if(!S.sound)return;audio();if(AC&&SFX[n])SFX[n]();}
document.addEventListener('pointerdown',()=>audio(),{once:true});
function soundIcon(){$('btn-sound').innerHTML=S.sound
  ?'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9"><path d="M4 9v6h4l5 4V5L8 9H4z" fill="currentColor" stroke="none"/><path d="M16 9a4 4 0 010 6M18.5 6.5a8 8 0 010 11"/></svg>'
  :'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9"><path d="M4 9v6h4l5 4V5L8 9H4z" fill="currentColor" stroke="none"/><path d="M16.5 9.5l5 5M21.5 9.5l-5 5"/></svg>';
  $('btn-sound').setAttribute('aria-pressed',S.sound);$('btn-sound').style.color=S.sound?'var(--brass-hi)':'var(--muted)';}
$('btn-sound').onclick=()=>{S.sound=!S.sound;localStorage.setItem('gh_sound',S.sound?'1':'0');soundIcon();toast(S.sound?'Sound on':'Sound muted','info',1800);if(S.sound)play('move');};
/* ═════════ nav / views ═════════ */
function show(v){S.view=v;document.body.dataset.view=v;
  document.querySelectorAll('.view').forEach(x=>x.classList.toggle('on',x.id==='view-'+v));
  document.querySelectorAll('.tab').forEach(t=>t.classList.toggle('on',t.dataset.v===v));
  if(v!=='game')document.body.dataset.board=S.theme==='auto'?'standard':S.theme;
  if(v==='game')$('resume').classList.remove('on');
  if(v==='ranks')pollRanks(true);
  if(v==='lobby')pollLobby(true);
  window.scrollTo({top:0,behavior:'instant'});
}
document.querySelectorAll('.tab').forEach(t=>t.onclick=()=>{if(t.dataset.v==='game'&&!S.gameId)return;show(t.dataset.v);});
$('brand').onclick=()=>show('lobby');
function meChips(){if(!S.me)return;
  const c=$('chip-credits'),r=$('chip-rating');
  const cn=c.querySelector('span:last-child'),rn=r.querySelector('span:last-child');
  if(cn.textContent!==fmtN(S.me.credits)){cn.textContent=fmtN(S.me.credits);c.classList.remove('flash');void c.offsetWidth;c.classList.add('flash');}
  rn.textContent=fmtN(S.me.rating);
  $('nav-name').textContent=S.me.name;avatar($('nav-av'),S.me.name);
  $('tab-game').style.display=S.gameId?'flex':'none';
  const myTurn=S.game&&S.game.status==='active'&&S.game.my===S.game.turn;
  $('tab-dot').style.display=myTurn?'block':'none';
}
/* ═════════ lobby ═════════ */
function tcLabel(base,inc){if(!base)return '∞';return Math.floor(base/60)+'+'+inc;}
function miniBoard(b){let h='';for(let i=0;i<64;i++){const p=b[i];const l=(Math.floor(i/8)+i%8)%2===0;h+='<i class="'+(l?'l':'d')+'">'+(p&&p!=='.'?'<span class="'+(p===p.toUpperCase()?'pw':'pb')+'">'+GLYPH[p.toUpperCase()]+'</span>':'')+'</i>';}return '<div class="mini">'+h+'</div>';}
function feedRow(g){
  const w=g.w?g.w.name:'?',b=g.b?g.b.name:'?';
  let core;
  if(g.result==='1/2-1/2')core=`<span class="draw">½</span> <b>${esc(w)}</b> · <b>${esc(b)}</b>`;
  else{const win=g.result==='1-0'?w:b,lose=g.result==='1-0'?b:w;core=`<span class="win">♔ ${esc(win)}</span> <span style="color:var(--muted)">def.</span> <span class="lose">${esc(lose)}</span>`;}
  const pot=g.wager>0&&g.result!=='1/2-1/2'?`<span class="cr">+${fmtN(g.wager)} EVOTE</span>`:'';
  return `<div class="feedrow">${core}<span class="vtag ${g.variant}">${VMETA[g.variant].name}</span>${pot}<span class="ago" style="margin-left:auto">${REASONS[g.reason]||g.reason} · ${ago(g.ended)}</span></div>`;
}
function renderChat(list,rows,scope){
  const nearBottom=list.scrollHeight-list.scrollTop-list.clientHeight<60;
  for(const m of rows){
    const d=document.createElement('div');
    if(m.kind==='system'){d.className='msg sys';d.textContent=m.body;}
    else{d.className='msg';const mine=S.me&&m.uid===S.me.id;
      d.innerHTML=`<span class="au" style="color:${mine?'var(--brass-hi)':hue(m.name)}">${esc(m.name)}</span>${esc(m.body)}<span class="tm">${new Date(m.at).toTimeString().slice(0,5)}</span>`;
      if(scope==='game'&&!mine&&S.view==='game')play('chat');}
    list.appendChild(d);
  }
  while(list.children.length>220)list.firstChild.remove();
  if(nearBottom||rows.length)list.scrollTop=list.scrollHeight;
}
async function pollLobby(force){
  if(S.busy.lobby||(S.view!=='lobby'&&!force))return;S.busy.lobby=true;
  try{
    const r=await api('lobby',{chat_since:S.lobbyChatSince},false);
    S.me=r.me;meChips();
    $('st-online').textContent=r.stats.online;$('st-live').textContent=r.stats.live;$('st-moves').textContent=fmtN(r.stats.moves);
    if(S.me.guest&&!S.welcomeX){$('welcome').style.display='flex';$('welcome-name').textContent=S.me.name;}else $('welcome').style.display='none';
    $('open-count').textContent=r.open.length+' waiting';
    $('open-list').innerHTML=r.open.length?r.open.map(g=>{
      const mine=g.mine;
      return `<div class="crow"><div class="who"><b><span class="nm">${esc(g.host.name)}</span><span class="rt">${g.host.rating}</span>${g.host.house?'<span class="mtag house">house</span>':''}${g.priv?'<span class="mtag">🔒 private</span>':''}</b>
      <div class="sub"><span class="vtag ${g.variant}">${VMETA[g.variant].icon} ${VMETA[g.variant].name}</span><span class="mtag">${g.tc}</span>${g.rated?'<span class="mtag">rated</span>':'<span class="mtag">casual</span>'}${g.wager?`<span class="mtag wager">⛁ ${g.wager}</span>`:''}<span class="mtag">plays ${g.seat==='w'?'White':'Black'}</span></div></div>
      ${mine?`<button class="btn ghost sm" data-open="${g.id}">Waiting…</button>`:`<button class="btn pri sm" data-join="${g.id}">Join</button>`}</div>`;
    }).join(''):'<div class="empty">The hall is quiet — set the first table.</div>';
    $('live-list').innerHTML=r.live.length?r.live.map(g=>`<div class="crow">${miniBoard(g.b)}
      <div class="who"><b><span class="nm">${esc(g.w?g.w.name:'?')} <span style="color:var(--muted)">vs</span> ${esc(g.b?g.b.name:'?')}</span>${g.demo?'<span class="mtag demo">exhibition</span>':''}</b>
      <div class="sub"><span class="vtag ${g.variant}">${VMETA[g.variant].name}</span><span class="mtag">${g.tc}</span><span class="mtag">move ${Math.floor(g.ply/2)+1}</span>${g.wager?`<span class="mtag wager">⛁ ${g.wager}</span>`:''}<span class="mtag live">● live</span></div></div>
      <div style="text-align:right"><div class="ago" style="margin-bottom:5px">👁 ${g.specs}</div><button class="btn ghost sm" data-watch="${g.id}">Watch</button></div></div>`).join(''):'<div class="empty">No tables in play right now.</div>';
    $('feed-list').innerHTML=r.recent.length?r.recent.slice(0,8).map(feedRow).join(''):'<div class="empty">No verdicts yet.</div>';
    $('online-strip').innerHTML=r.online.map(u=>`<span class="avatar" style="background:${hue(u.name)}" title="${esc(u.name)} · ${u.rating}">${esc(u.name[0].toUpperCase())}</span>`).join('')+`<span class="cnt">● ${r.stats.online} online</span>`;
    renderChat($('lobby-chat'),r.chat,'lobby');
    if(r.chat.length)S.lobbyChatSince=r.chat[r.chat.length-1].id;
    const ra=r.my_active;
    if(ra&&S.view!=='game'){$('resume').classList.add('on');$('resume').classList.toggle('urgent',ra.my_turn);$('resume-txt').textContent=`Live vs ${ra.opp}${ra.my_turn?' — your move!':''}`;$('resume').dataset.id=ra.id;}
    else $('resume').classList.remove('on');
  }catch(e){}
  S.busy.lobby=false;
}
$('resume').onclick=()=>{const id=+$('resume').dataset.id;if(id)openGame(id);};
document.addEventListener('click',async e=>{
  const j=e.target.closest('[data-join]'),w=e.target.closest('[data-watch]'),o=e.target.closest('[data-open]');
  if(j){try{const r=await api('join',{id:+j.dataset.join});openGame(r.id);}catch(err){toast(err.message,'error');}}
  if(w)openGame(+w.dataset.watch);
  if(o)openGame(+o.dataset.open);
});
$('welcome-x').onclick=()=>{S.welcomeX=true;localStorage.setItem('gh_wx','1');$('welcome').style.display='none';};
$('welcome-claim').onclick=()=>openDrawer();
async function sendChat(scope,input){
  const body=input.value.trim();if(!body)return;input.value='';
  try{await api('chat',{scope,body});if(scope==='lobby')pollLobby(true);else pollGame(true);}
  catch(err){toast(err.message,'error');input.value=body;}
}
$('lobby-send').innerHTML='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 11l18-8-8 18-2-8-8-2z"/></svg>';
$('game-send').innerHTML=$('lobby-send').innerHTML;
$('lobby-send').onclick=()=>sendChat('lobby',$('lobby-input'));
$('lobby-input').addEventListener('keydown',e=>{if(e.key==='Enter')sendChat('lobby',$('lobby-input'));});
$('game-send').onclick=()=>sendChat(S.gameId,$('game-input'));
$('game-input').addEventListener('keydown',e=>{if(e.key==='Enter')sendChat(S.gameId,$('game-input'));});
['Good luck!','Good game!','Nice move!','Oops!'].forEach(q=>{const b=document.createElement('button');b.textContent=q;b.onclick=()=>{if(S.gameId)sendChat(S.gameId,{value:q});};$('quickrow').appendChild(b);});
/* create panel */
TCS.forEach(([b,i,t,n])=>{const el=document.createElement('button');el.className='tcchip'+(b===300?' on':'');el.innerHTML=`<b>${t}</b><small>${n}</small>`;el.onclick=()=>{S.create.tc=[b,i];document.querySelectorAll('.tcchip').forEach(x=>x.classList.remove('on'));el.classList.add('on');};$('tcchips').appendChild(el);});
[0,0.1,0.5,1,5].forEach(w=>{const b=document.createElement('button');b.textContent=w;b.className=w===0?'on':'';b.onclick=()=>setWager(w);$('wpresets').appendChild(b);});
function setWager(w){const mx=(S.me&&S.me.evote&&S.me.evote.max_wager)||100;w=Math.max(0,Math.min(mx,Math.round((+w||0)*1000)/1000));if(S.create.opp==='ai')w=0;S.create.wager=w;$('w-input').value=w;
  document.querySelectorAll('#wpresets button').forEach(b=>b.classList.toggle('on',+b.textContent===w));
  const short=S.me&&w>S.me.credits;$('w-hint').textContent=short?'Not enough EVOTE for that wager - deposit in the Account panel.':'Winner takes the pot. Draws refund.';$('w-hint').classList.toggle('warn',!!short);}
$('w-minus').onclick=()=>setWager(S.create.wager-0.1);$('w-plus').onclick=()=>setWager(S.create.wager+0.1);
$('w-input').addEventListener('change',()=>setWager(+$('w-input').value));
document.querySelectorAll('#seg-opp button').forEach(b=>b.onclick=()=>{S.create.opp=b.dataset.o;
  document.querySelectorAll('#seg-opp button').forEach(x=>x.classList.toggle('on',x===b));
  $('ai-level-row').style.display=b.dataset.o==='ai'?'block':'none';
  $('sw-rated').classList.toggle('dis',b.dataset.o==='ai');$('sw-priv').classList.toggle('dis',b.dataset.o==='ai');
  if(b.dataset.o==='ai'){setWager(0);S.create.rated=false;S.create.priv=false;$('sw-rated').classList.remove('on');$('sw-priv').classList.remove('on');}
  $('btn-create').textContent=b.dataset.o==='ai'?'Start vs computer':'Open challenge';});
$('sel-level').onchange=()=>S.create.level=+$('sel-level').value;
document.querySelectorAll('.vcard').forEach(c=>c.onclick=()=>{S.create.variant=c.dataset.v;document.querySelectorAll('.vcard').forEach(x=>x.classList.toggle('on',x===c));});
document.querySelectorAll('#seg-side button').forEach(b=>b.onclick=()=>{S.create.side=b.dataset.s;document.querySelectorAll('#seg-side button').forEach(x=>x.classList.toggle('on',x===b));});
function bindSwitch(el,key){const f=()=>{if(el.classList.contains('dis'))return;el.classList.toggle('on');S.create[key]=el.classList.contains('on');el.setAttribute('aria-checked',S.create[key]);};el.onclick=f;el.onkeydown=e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();f();}};}
bindSwitch($('sw-rated'),'rated');bindSwitch($('sw-priv'),'priv');
$('btn-create').onclick=async()=>{
  const c=S.create;
  if(c.wager>S.me.credits){toast('Not enough EVOTE for that wager - deposit in the Account panel','error');return;}
  $('btn-create').disabled=true;
  try{
    const r=await api('create',{variant:c.variant,base:c.tc[0],inc:c.tc[1],rated:c.rated,wager:+(+c.wager).toFixed(3),priv:c.priv,side:c.side,opp:c.opp,level:c.level});
    toast(r.status==='active'?'Game on — good luck!':'Table set — waiting for a challenger','gold');
    await openGame(r.id);
    if(c.priv&&r.status==='open')showInvite(r.code,true);
  }catch(e){toast(e.message,'error');}
  $('btn-create').disabled=false;pollLobby(true);
};
/* ═════════ board ═════════ */
const boardEl=$('board'),sqEl=$('squares'),pcEl=$('pieces'),fxEl=$('fx');
let pieceMap=new Map();
function visOf(i){return S.flip?63-i:i;}
function idxAt(e){const r=boardEl.getBoundingClientRect();const f=Math.floor((e.clientX-r.left)/r.width*8),rr=Math.floor((e.clientY-r.top)/r.height*8);if(f<0||f>7||rr<0||rr>7)return -1;const vi=rr*8+f;return S.flip?63-vi:vi;}
function buildSquares(){sqEl.innerHTML='';
  for(let vi=0;vi<64;vi++){const i=S.flip?63-vi:vi;const d=document.createElement('div');const r=Math.floor(i/8),f=i%8;
    d.className='sq '+((r+f)%2===0?'l':'d');d.dataset.i=i;d.style.setProperty('--i',vi);
    const vr=Math.floor(vi/8),vf=vi%8;
    if(vr===7){const c=document.createElement('span');c.className='co f';c.textContent='abcdefgh'[f];d.appendChild(c);}
    if(vf===0){const c=document.createElement('span');c.className='co r';c.textContent=8-r;d.appendChild(c);}
    sqEl.appendChild(d);}
}
function sqDiv(i){return sqEl.children[visOf(i)];}
function setPiecePos(el,i){const vi=visOf(i);el.style.left=(vi%8*12.5)+'%';el.style.top=(Math.floor(vi/8)*12.5)+'%';}
function makePiece(p,i){const el=document.createElement('span');el.className='piece '+(p===p.toUpperCase()?'pw':'pb');el.textContent=GLYPH[p.toUpperCase()];el.dataset.p=p;setPiecePos(el,i);return el;}
function renderPieces(bstr,lastRec,animate){
  const target=new Map();for(let i=0;i<64;i++)if(bstr[i]&&bstr[i]!=='.')target.set(i,bstr[i]);
  const old=pieceMap;pieceMap=new Map();
  let movedFrom=-1,movedTo=-1;
  if(animate&&lastRec){movedFrom=lastRec.f;movedTo=lastRec.t;}
  for(const[i,el]of old){
    const tp=target.get(i);
    if(tp!==undefined&&el.dataset.p===tp){pieceMap.set(i,el);target.delete(i);continue;}
    if(i===movedFrom&&target.has(movedTo)){
      el.dataset.p=target.get(movedTo);el.textContent=GLYPH[target.get(movedTo).toUpperCase()];
      el.className='piece '+(target.get(movedTo)===target.get(movedTo).toUpperCase()?'pw':'pb');
      setPiecePos(el,movedTo);pieceMap.set(movedTo,el);target.delete(movedTo);continue;}
    el.classList.add('gone');setTimeout(()=>el.remove(),200);
  }
  if(animate&&lastRec&&/^O-O/.test(lastRec.san)){
    const t=lastRec.t;const rf=t%8===6?t+1:t-2,rt=t%8===6?t-1:t+1;
    const el=pieceMap.get(rf);if(el&&target.has(rt)){pieceMap.delete(rf);setPiecePos(el,rt);pieceMap.set(rt,el);target.delete(rt);}
  }
  for(const[i,p]of target){const el=makePiece(p,i);pcEl.appendChild(el);pieceMap.set(i,el);}
  for(const[i,el]of pieceMap){el.dataset.p=bstr[i];}
}
function currentBoardStr(){if(S.review>=0&&S.game&&S.game.allMoves[S.review])return S.game.allMoves[S.review].b;return S.game?S.game.board:null;}
function renderHighlights(){
  const g=S.game;if(!g)return;
  const last=S.review>=0?g.allMoves[S.review]:(g.len?g.allMoves[g.len-1]:null);
  for(const d of sqEl.children){d.classList.remove('hl','sel','dot','ring','check','hov');}
  if(last){sqDiv(last.f)?.classList.add('hl');sqDiv(last.t)?.classList.add('hl');}
  const ck=S.review>=0?(last?last.ck:-1):g.ck;
  if(ck>=0)sqDiv(ck)?.classList.add('check');
  if(S.sel>=0&&S.review<0){sqDiv(S.sel)?.classList.add('sel');
    const b=currentBoardStr();
    for(const m of S.legal)if(m.f===S.sel){const d=sqDiv(m.t);if(!d)continue;
      const isCap=(b[m.t]&&b[m.t]!=='.')||Math.abs(m.t-S.sel)===7||Math.abs(m.t-S.sel)===9;
      d.classList.add(isCap?'ring':'dot');}}
}
function renderBoard(animate,lastRec){
  const b=currentBoardStr();if(!b)return;
  renderPieces(b,lastRec,animate);renderHighlights();
}
function sizeBoard(){const w=boardEl.getBoundingClientRect().width;boardEl.style.setProperty('--pf',(w*.096)+'px');}
new ResizeObserver(sizeBoard).observe(boardEl);window.addEventListener('resize',sizeBoard);
function explodeFX(i){
  const vi=visOf(i),x=(vi%8+.5)*12.5,y=(Math.floor(vi/8)+.5)*12.5;
  const ring=document.createElement('div');ring.className='flashring';const sz=boardEl.clientWidth/8;
  ring.style.cssText=`left:calc(${x}% - ${sz/2}px);top:calc(${y}% - ${sz/2}px);width:${sz}px;height:${sz}px`;fxEl.appendChild(ring);setTimeout(()=>ring.remove(),520);
  const cols=['#ff7a3c','#ffcf7d','#ff6257','#f2ead6'];
  for(let k=0;k<16;k++){const s=document.createElement('span');s.className='spark';const a=Math.random()*Math.PI*2,d=30+Math.random()*55;
    s.style.cssText=`left:${x}%;top:${y}%;background:${cols[k%4]};--tx:${Math.cos(a)*d}px;--ty:${Math.sin(a)*d}px;box-shadow:0 0 8px ${cols[k%4]}`;
    fxEl.appendChild(s);setTimeout(()=>s.remove(),700);}
  boardEl.classList.remove('shake');void boardEl.offsetWidth;boardEl.classList.add('shake');
}
/* pointer interaction */
function myTurnLive(){const g=S.game;return g&&g.status==='active'&&S.review<0&&g.my===g.turn&&g.ai_color!==g.my&&!S.pending;}
function selectSq(i){S.sel=i;renderHighlights();}
function tryMove(f,t){
  const cands=S.legal.filter(m=>m.f===f&&m.t===t);
  if(!cands.length){play('invalid');S.sel=-1;renderHighlights();return;}
  if(cands.length>1&&cands[0].p){showPromo(cands);return;}
  sendMove(cands[0]);
}
function showPromo(cands){
  closePromo();const t=cands[0].t,vi=visOf(t),col=vi%8,row=Math.floor(vi/8);
  const box=document.createElement('div');box.className='promo';
  const down=row<4;box.style.left=(col*12.5)+'%';box.style.width='12.5%';
  box.style[down?'top':'bottom']=(down?row:7-row)*12.5+'%';
  const myC=S.game.my;
  cands.forEach(m=>{const b=document.createElement('button');b.className=myC==='w'?'pw':'pb';b.textContent=GLYPH[m.p.toUpperCase()];b.title=m.p.toUpperCase();b.onclick=ev=>{ev.stopPropagation();closePromo();sendMove(m);};box.appendChild(b);});
  boardEl.appendChild(box);S.promo=box;
  setTimeout(()=>document.addEventListener('pointerdown',promoOutside,{once:true}),10);
}
function promoOutside(e){if(S.promo&&!S.promo.contains(e.target)){closePromo();}else if(S.promo){document.addEventListener('pointerdown',promoOutside,{once:true});}}
function closePromo(){if(S.promo){S.promo.remove();S.promo=null;}}
async function sendMove(m){
  if(S.pending)return;S.pending=true;
  const el=pieceMap.get(m.f);if(el){const taken=pieceMap.get(m.t);if(taken&&taken!==el){taken.classList.add('gone');setTimeout(()=>taken.remove(),200);}
    setPiecePos(el,m.t);pieceMap.delete(m.f);pieceMap.set(m.t,el);}
  S.sel=-1;renderHighlights();
  const ply=S.have;
  try{
    const r=await api('move',{id:S.gameId,f:m.f,t:m.t,p:m.p,ply,chat_since:S.chatSince});
    S.pending=false;ingest(r,true,m);
  }catch(e){S.pending=false;toast(e.message,'error');S.have=0;pollGame(true);}
}
boardEl.addEventListener('pointerdown',e=>{
  if(S.promo)return;
  const i=idxAt(e);if(i<0)return;
  if(S.review>=0&&S.game&&S.game.status==='active'){S.review=-1;renderGame(null);toast('Back to the live board','info',1600);return;}
  if(!myTurnLive())return;
  const b=currentBoardStr();const p=b[i];
  const mine=p&&p!=='.'&&((S.game.my==='w')===(p===p.toUpperCase()));
  if(S.sel>=0&&i!==S.sel&&(S.legal.some(m=>m.f===S.sel&&m.t===i))){tryMove(S.sel,i);return;}
  if(mine){
    selectSq(i);
    const src=pieceMap.get(i);if(!src)return;
    const ghost=makePiece(p,i);ghost.classList.add('ghost');const sz=boardEl.clientWidth/8;
    ghost.style.width=sz+'px';ghost.style.height=sz+'px';ghost.style.fontSize=getComputedStyle(boardEl).getPropertyValue('--pf');
    document.body.appendChild(ghost);src.classList.add('dim');
    S.drag={from:i,ghost,src,sz,moved:false};
    moveGhost(e);boardEl.setPointerCapture(e.pointerId);
  }else if(S.sel>=0){tryMove(S.sel,i);}
});
function moveGhost(e){const d=S.drag;if(!d)return;d.ghost.style.left=(e.clientX-d.sz/2)+'px';d.ghost.style.top=(e.clientY-d.sz/2)+'px';
  const i=idxAt(e);for(const x of sqEl.children)x.classList.remove('hov');if(i>=0&&i!==d.from)sqDiv(i)?.classList.add('hov');}
boardEl.addEventListener('pointermove',e=>{if(S.drag){S.drag.moved=true;moveGhost(e);}});
boardEl.addEventListener('pointerup',e=>{
  const d=S.drag;if(!d)return;S.drag=null;
  d.ghost.remove();d.src.classList.remove('dim');for(const x of sqEl.children)x.classList.remove('hov');
  const i=idxAt(e);
  if(i>=0&&i!==d.from&&S.legal.some(m=>m.f===d.from&&m.t===i)){tryMove(d.from,i);}
  else{renderHighlights();}
});
boardEl.addEventListener('pointercancel',()=>{if(S.drag){S.drag.ghost.remove();S.drag.src.classList.remove('dim');S.drag=null;renderHighlights();}});
/* ═════════ game view ═════════ */
async function openGame(id){
  S.gameId=id;S.game=null;S.have=0;S.chatSince=0;S.review=-1;S.resultShown=false;S.sel=-1;S.movesRendered=0;S.lastTickSec=-1;
  pcEl.innerHTML='';pieceMap=new Map();
  $('game-chat').innerHTML='';$('moveslist').innerHTML='<div class="empty">No moves yet — White to open.</div>';
  $('resultbar').classList.remove('on');$('drawbar').classList.remove('on');closePromo();
  try{
    const r=await api('game',{id,have:0,chat_since:0},false);
    S.flip=r.my==='b';buildSquares();
    ingest(r,false,null);
    if(r.status==='active'&&r.len===0)play('start');
    if(r.status!=='active')S.resultShown=true;
    show('game');boardEl.classList.add('enter');setTimeout(()=>boardEl.classList.remove('enter'),800);
    sizeBoard();meChips();
  }catch(e){toast(e.message,'error');S.gameId=null;meChips();}
}
function ingest(r,fromMove,myMove){
  const prev=(S.game&&S.game.id===r.id)?S.game:null;
  const prevLen=prev?S.have:0;
  let all;
  if(r.reset||!prev||prevLen===0)all=r.moves.slice();
  else all=prev.allMoves.concat(r.moves);
  if(all.length>r.len)all=all.slice(-r.len);
  const newRecs=all.slice(prevLen);
  const wasActive=prev&&prev.status==='active';
  const wasOpen=prev&&prev.status==='open';
  r.allMoves=all;S.game=r;S.have=r.len;
  let lastRemote=null;
  newRecs.forEach((rec,ix)=>{
    const mover=(prevLen+ix)%2===0?'w':'b';
    const optimistic=fromMove&&ix===0&&myMove&&mover===r.my;
    if(rec.exp&&rec.exp.length){explodeFX(rec.t);play('explosion');}
    else if(rec.cap&&rec.cap.length)play('capture');
    else play('move');
    if(rec.ck>=0)setTimeout(()=>play('check'),120);
    if(!optimistic)lastRemote=rec;
  });
  S.legal=r.legal||[];
  if(S.review>=0&&newRecs.length&&r.status==='active'&&r.my===r.turn){S.review=-1;toast('Your move - back to the live board','info',2200);}
  S.clock={cw:r.cw,cb:r.cb,turn:r.turn,base:r.base,active:r.status==='active',at:performance.now()};
  renderGame(lastRemote);
  renderChat($('game-chat'),r.chat||[],'game');
  if(r.chat&&r.chat.length)S.chatSince=r.chat[r.chat.length-1].id;
  if(r.me_lite&&S.me){S.me.credits=r.me_lite.credits;S.me.rating=r.me_lite.rating;}
  if(wasOpen&&r.status==='active'){play('start');toast('A challenger sits down — game on!','gold');}
  if(wasActive&&r.status!=='active'){
    if(r.my!=='spec'&&!S.resultShown){S.resultShown=true;showResult(r);}
    else if(r.my==='spec')play('draw');
  }
  meChips();
}
function trays(){
  const g=S.game;const byW=[],byB=[];
  g.allMoves.forEach((rec,ix)=>{(ix%2===0?byW:byB).push(...(rec.cap||[]));});
  const sum=a=>a.reduce((s,p)=>s+VAL[p.toLowerCase()],0);
  return {w:{pieces:byW,adv:sum(byW)-sum(byB)},b:{pieces:byB,adv:sum(byB)-sum(byW)}};
}
function trayHTML(t){
  const order={q:0,r:1,b:2,n:3,p:4,k:5};
  const ps=t.pieces.slice().sort((a,b)=>order[a.toLowerCase()]-order[b.toLowerCase()]);
  return ps.map(p=>`<span class="${p===p.toUpperCase()?'pw':'pb'}">${GLYPH[p.toUpperCase()]}</span>`).join('')+(t.adv>0?`<span class="adv">+${t.adv}</span>`:'');
}
function playerCard(side,pos){
  const g=S.game;const u=g[side];
  const av=$(pos+'-av'),nm=$(pos+'-name'),tags=$(pos+'-tags');
  if(u){avatar(av,u.name);nm.textContent=u.name+(g.my===side?' · you':'');
    tags.innerHTML=(u.ai?'<span class="mtag house">engine'+(g.ai_level?' L'+g.ai_level:'')+'</span>':u.house?'<span class="mtag house">house</span>':'')+`<span class="rt" style="font-family:var(--mono);font-size:11px;color:var(--muted)">${u.rating}</span>`;}
  else{av.textContent='?';av.style.background='var(--felt-700)';nm.textContent='Waiting for a challenger…';tags.innerHTML='';}
  const t=trays();$(pos+'-tray').innerHTML=trayHTML(t[side]);
  const isTurn=g.status==='active'&&g.turn===side;
  $(pos==='top'?'pc-top':'pc-bot').classList.toggle('turn',isTurn);
  const thinking=S.pending&&g.ai_color===side;
  $(pos+'-think').style.display=thinking?'inline':'none';
}
function renderGame(lastRemote){
  const g=S.game;if(!g)return;
  document.body.dataset.board=S.theme==='auto'?g.variant:S.theme;
  const topSide=S.flip?'w':'b',botSide=S.flip?'b':'w';
  playerCard(topSide,'top');playerCard(botSide,'bot');
  renderBoard(!!lastRemote,lastRemote||(S.review<0&&g.len?g.allMoves[g.len-1]:null));
  /* moves list */
  const ml=$('moveslist');
  if(S.movesRendered===0&&g.len>0)ml.innerHTML='';
  if(S.movesRendered>g.len){ml.innerHTML='';S.movesRendered=0;}
  for(let i=S.movesRendered;i<g.len;i++){
    if(i%2===0){const row=document.createElement('div');row.className='mvrow';row.innerHTML=`<span class="n">${i/2+1}.</span>`;ml.appendChild(row);}
    const row=ml.lastElementChild;const b=document.createElement('button');b.textContent=g.allMoves[i].san;b.dataset.ply=i;
    b.onclick=()=>{S.review=+b.dataset.ply;renderGame(null);};
    row.appendChild(b);
  }
  S.movesRendered=g.len;
  ml.querySelectorAll('button').forEach(b=>b.classList.toggle('cur',+b.dataset.ply===(S.review>=0?S.review:g.len-1)));
  if(S.review<0)ml.scrollTop=ml.scrollHeight;
  $('moves-meta').textContent=g.len?`${Math.ceil(g.len/2)} moves`:'awaiting 1.e4';
  updateReview();
  /* status strip */
  $('status-strip').innerHTML=`<span class="vtag ${g.variant}">${VMETA[g.variant].icon} ${VMETA[g.variant].name}</span>
    <span class="mtag">${tcLabel(g.base,g.inc)}</span><span class="mtag">${g.rated?'rated':'casual'}</span>
    ${g.wager?`<span class="mtag wager">⛁ ${fmtN(g.wager)} · pot ${fmtN(g.wager*2)} EVOTE</span>`:''}${g.priv?'<span class="mtag">🔒 private</span>':''}
    ${g.demo?'<span class="mtag demo">exhibition</span>':''}<span class="mtag live">👁 ${g.specs}</span>
    ${g.my==='spec'?'<span class="mtag house">spectating</span>':''}`;
  $('spec-meta').textContent=`👁 ${g.specs} watching`;
  /* controls visibility */
  const seated=g.my!=='spec';
  $('btn-resign').style.display=seated&&g.status==='active'?'':'none';
  $('btn-draw').style.display=seated&&g.status==='active'&&!g.ai_color?'':'none';
  $('btn-abort').style.display=seated&&g.status==='active'&&g.len<2?'':'none';
  $('btn-claimwin').style.display=seated&&g.status==='active'&&g.claim_in===0?'':'none';
  $('btn-share').style.display=g.status!=='finished'&&g.status!=='aborted'?'':'none';
  /* waiting overlay */
  const waiting=g.status==='open'&&seated;
  $('wait-overlay').classList.toggle('on',waiting);
  if(waiting)$('wait-sub').textContent=g.priv?'Private table — share the invite link to bring someone in.':'Listed in the hall — or share the invite link.';
  /* draw bar */
  const db=$('drawbar');
  if(g.status==='active'&&g.draw_by&&seated){
    db.classList.add('on');
    if(g.draw_by===S.me.id){$('draw-txt').textContent='Draw offered — waiting for the reply…';$('draw-yes').style.display='none';$('draw-no').textContent='Cancel';}
    else{$('draw-txt').textContent='Your opponent offers a draw';$('draw-yes').style.display='';$('draw-no').textContent='Decline';}
  }else db.classList.remove('on');
  /* result bar */
  if(g.status==='finished'||g.status==='aborted'){
    $('resultbar').classList.add('on');
    const verdict=g.status==='aborted'?'Table aborted':g.result==='1/2-1/2'?'Draw':(g.winner===S.me.id?'You won':(seated?'You lost':(g.result==='1-0'?g.w.name:g.b.name)+' won'));
    $('rb-title').textContent=verdict+' · '+(REASONS[g.reason]||g.reason||'');
    const bits=[];
    if(seated&&(g.dw||g.db)){const d=g.my==='w'?g.dw:g.db;bits.push((d>=0?'+':'')+d+' rating');}
    if(seated&&(g.pw||g.pb)){const d=g.my==='w'?g.pw:g.pb;bits.push((d>=0?'+':'')+fmtN(d)+' EVOTE');}
    $('rb-sub').textContent=bits.join(' · ')||(g.status==='aborted'?'Wagers refunded.':'A clean result.');
    $('rb-rematch').style.display=seated&&g.status==='finished'?'':'none';
  }else $('resultbar').classList.remove('on');
  meChips();
}
function updateReview(){
  const g=S.game;if(!g)return;
  const rb=$('reviewbar');
  if(S.review>=0){rb.classList.add('on');$('review-txt').textContent=`Reviewing ply ${S.review+1} · ${g.allMoves[S.review]?g.allMoves[S.review].san:''}`;renderBoard(false,g.allMoves[S.review]);}
  else{rb.classList.remove('on');}
}
$('btn-live').onclick=()=>{S.review=-1;renderGame(null);};
$('btn-flip').onclick=()=>{S.flip=!S.flip;pcEl.innerHTML='';pieceMap=new Map();buildSquares();renderBoard(false,null);sizeBoard();};
$('sel-theme').value=S.theme;
$('sel-theme').onchange=()=>{S.theme=$('sel-theme').value;localStorage.setItem('gh_theme',S.theme);document.body.dataset.board=S.theme==='auto'?(S.game?S.game.variant:'standard'):S.theme;};
$('btn-share').onclick=()=>{if(S.game)showInvite(S.game.code,S.game.status==='open');};
$('wait-copy').onclick=()=>{if(S.game)copyText(inviteURL(S.game.code));};
$('wait-cancel').onclick=async()=>{try{await api('cancel',{id:S.gameId});toast('Table cancelled — wager refunded','info');S.gameId=null;S.game=null;meChips();show('lobby');pollLobby(true);}catch(e){toast(e.message,'error');}};
let resignArm=0;
$('btn-claimwin').onclick=async()=>{if(!confirm('Your opponent has not moved for a day. Claim the win?'))return;try{await api('claim_win',{id:S.gameId});pollGame(true);}catch(e){toast(e.message,'error');}};
$('btn-resign').onclick=async()=>{
  if(Date.now()-resignArm>3000){resignArm=Date.now();$('btn-resign').textContent='Sure?';setTimeout(()=>{$('btn-resign').textContent='⚑ Resign';},3000);return;}
  $('btn-resign').textContent='⚑ Resign';
  try{await api('resign',{id:S.gameId});pollGame(true);}catch(e){toast(e.message,'error');}
};
$('btn-abort').onclick=async()=>{try{await api('abort',{id:S.gameId});pollGame(true);}catch(e){toast(e.message,'error');}};
$('btn-draw').onclick=async()=>{try{await api('draw',{id:S.gameId,act:'offer'});pollGame(true);}catch(e){toast(e.message,'error');}};
$('draw-yes').onclick=async()=>{try{await api('draw',{id:S.gameId,act:'accept'});pollGame(true);}catch(e){toast(e.message,'error');}};
$('draw-no').onclick=async()=>{try{await api('draw',{id:S.gameId,act:'decline'});pollGame(true);}catch(e){toast(e.message,'error');}};
$('btn-leave').onclick=()=>{const g=S.game;if(g&&g.status==='active'&&g.my===g.turn)toast('Your clock keeps running while you are away','info');show('lobby');};
$('btn-pgn').onclick=()=>{
  const g=S.game;if(!g||!g.len){toast('No moves to export yet','info');return;}
  let pgn=`[Event "Gambit Hall"]\n[Site "${location.origin}"]\n[Variant "${g.variant}"]\n[White "${g.w?g.w.name:'?'}"]\n[Black "${g.b?g.b.name:'?'}"]\n[TimeControl "${g.base}+${g.inc}"]\n[Result "${g.result||'*'}"]\n\n`;
  g.allMoves.forEach((m,i)=>{if(i%2===0)pgn+=(i/2+1)+'. ';pgn+=m.san+' ';});
  pgn+=(g.result||'*');copyText(pgn);
};
async function pollGame(force){
  if(S.busy.game||!S.gameId||(S.view!=='game'&&!force))return;
  if(S.pending&&!force)return;
  S.busy.game=true;
  try{const r=await api('game',{id:S.gameId,have:S.have,chat_since:S.chatSince},false);ingest(r,false,null);}
  catch(e){}
  S.busy.game=false;
}
/* clocks rAF */
function tickClocks(){
  requestAnimationFrame(tickClocks);
  const g=S.game,c=S.clock;if(!g||!c||S.view!=='game')return;
  const el=performance.now()-c.at;
  const topSide=S.flip?'w':'b',botSide=S.flip?'b':'w';
  let urgentMine=false,sec=-1;
  for(const[side,pos]of[[topSide,'top'],[botSide,'bot']]){
    const box=$(pos+'-clock'),span=box.querySelector('span'),bar=box.querySelector('.bar');
    if(!c.base){span.textContent='∞';bar.style.width='100%';box.classList.remove('active','urgent');continue;}
    let ms=(side==='w'?c.cw:c.cb)-(c.active&&c.turn===side?el:0);
    ms=Math.max(0,ms);
    span.textContent=fmtClock(ms,c.base);
    bar.style.width=Math.min(100,ms/(c.base*1000)*100)+'%';
    const active=c.active&&c.turn===side;
    box.classList.toggle('active',active);
    box.classList.toggle('urgent',active&&ms<30000);
    box.classList.toggle('flag',ms<=0&&g.status!=='open');
    if(active&&ms<10000&&g.my===side&&c.active){urgentMine=true;sec=Math.ceil(ms/1000);}
  }
  if(urgentMine&&sec!==S.lastTickSec){S.lastTickSec=sec;play('tick');}
}
requestAnimationFrame(tickClocks);
/* result modal */
function showResult(g){
  const seated=g.my!=='spec';
  const won=g.winner===S.me.id,draw=g.result==='1/2-1/2'||g.status==='aborted';
  const title=g.status==='aborted'?'Aborted':draw?'Draw':won?'Victory':'Defeat';
  $('res-title').textContent=title;$('res-title').className='verdict '+(g.status==='aborted'||draw?'draw':won?'win':'lose');
  $('res-glyph').textContent=won?'♔':draw?'½':'♚';
  $('res-sub').textContent=(REASONS[g.reason]||g.reason||'')+(g.variant!=='standard'?' · '+VMETA[g.variant].name:'');
  const ds=[];
  if(seated&&(g.dw||g.db)){const d=g.my==='w'?g.dw:g.db;ds.push(`<span class="delta ${d>=0?'up':'down'}">${d>=0?'+':''}${d} rating</span>`);}
  if(seated&&(g.pw||g.pb)){const d=g.my==='w'?g.pw:g.pb;ds.push(`<span class="delta ${d>=0?'up':'down'}">${d>=0?'+':''}${fmtN(d)} EVOTE</span>`);}
  if(g.status==='aborted')ds.push('<span class="delta">wagers refunded</span>');
  $('res-deltas').innerHTML=ds.join('')||'<span class="delta">casual game</span>';
  $('res-rematch').style.display=seated&&g.status==='finished'?'':'none';
  openScrim('scrim-result');
  play(g.status==='aborted'?'draw':draw?'draw':won?'win':'lose');
  if(won)confetti();
}
function confetti(){
  const box=$('confetti');box.innerHTML='';
  const cols=['#e6a83c','#ffcf7d','#f2ead6','#7ede83','#5db2ff'];
  for(let i=0;i<26;i++){const s=document.createElement('span');s.className='conf';
    s.style.cssText=`background:${cols[i%5]};--tx:${(Math.random()*2-1)*220}px;--ty:${60+Math.random()*220}px;--rot:${(Math.random()*2-1)*540}deg;animation-delay:${Math.random()*.15}s`;
    box.appendChild(s);setTimeout(()=>s.remove(),1500);}
}
async function doRematch(){
  try{const r=await api('rematch',{id:S.gameId});closeScrims();
    if(r.active)openGame(r.id);
    else{toast('Rematch posted in the hall — waiting for your opponent','gold');openGame(r.id);}
  }catch(e){toast(e.message,'error');}
}
$('res-rematch').onclick=doRematch;$('rb-rematch').onclick=doRematch;
$('res-review').onclick=()=>{closeScrims();};
$('res-lobby').onclick=()=>{closeScrims();show('lobby');};
$('rb-lobby').onclick=()=>show('lobby');
/* ═════════ ranks ═════════ */
async function pollRanks(force){
  if(S.busy.ranks||(S.view!=='ranks'&&!force))return;S.busy.ranks=true;
  try{
    const r=await api('ranks',{},false);
    $('my-rank-line').textContent=`You sit at #${r.my_rank} with ${fmtN(S.me.rating)}.`;
    const pods=[1,0,2];
    $('podium').innerHTML=pods.map(ix=>{const u=r.leaders[ix];if(!u)return '<div class="pod"></div>';
      return `<div class="pod p${ix+1}"><div class="medal">${ix===0?'♔':ix===1?'♕':'♖'}</div><b>${esc(u.name)}</b><div class="r">${u.rating}</div><div class="wl">${u.w}W · ${u.l}L · ${u.d}D${u.house?' · house':''}</div></div>`;}).join('');
    $('rank-body').innerHTML=r.leaders.map((u,i)=>`<tr class="${u.id===S.me.id?'me':''}"><td class="num rk">${i+1}</td><td><b>${esc(u.name)}</b>${u.house?' <span class="mtag house">house</span>':''}${u.id===S.me.id?' <span class="mtag wager">you</span>':''}</td><td class="num" style="color:var(--brass-hi)">${u.rating}</td><td class="num"><span style="color:var(--green)">${u.w}</span> / <span style="color:var(--red)">${u.l}</span> / ${u.d}</td><td class="num">${u.gp}</td></tr>`).join('');
    $('ranks-feed').innerHTML=r.recent.map(feedRow).join('')||'<div class="empty">No games yet.</div>';
  }catch(e){}
  S.busy.ranks=false;
}
/* ═════════ account ═════════ */
function openDrawer(){
  $('drawer').classList.add('on');document.body.classList.add('lock');
  const m=S.me;avatar($('dr-av'),m.name);$('dr-name').textContent=m.name;
  $('dr-since').textContent='member since '+new Date(m.created).toLocaleDateString();
  $('dr-stats').innerHTML=[['♔ '+m.rating,'rating'],[m.w+' / '+m.l+' / '+m.d,'W / L / D'],[fmtN(m.credits),'EVOTE'],[m.gp,'games'],[m.gp?Math.round(m.w/m.gp*100)+'%':'—','win rate'],[Math.max(1,Math.round((Date.now()-m.created)/86400000)),'days in hall']]
    .map(([b,s])=>`<div class="statcell"><b>${b}</b><span>${s}</span></div>`).join('');
  $('dr-claim').style.display=m.guest?'block':'none';
  S.keyRevealed=false;$('dr-key').textContent='••••••••••••••••••••••••••••••••';$('key-reveal').textContent='Reveal';
  const ev=m.evote||{};
  $('ev-state').innerHTML=!ev.ready?'<span class="warn">EVOTE is not set up on this site yet.</span>'
    :(m.guest?'Claim a name &amp; password above to deposit - your EVOTE then stays with your account.':'Balance <b>'+fmtN(m.credits)+' EVOTE</b>. Site address: <span style="font-family:var(--mono);word-break:break-all">'+esc(ev.site)+'</span>');
  $('ev-forms').style.display=ev.ready&&!m.guest?'':'none';
  $('dr-ip').textContent='Session: encrypted cookie · last seen from '+m.ip+' · account created from '+m.created_ip;
  loadHistory();
}
function closeDrawer(){$('drawer').classList.remove('on');document.body.classList.remove('lock');}
$('btn-account').onclick=openDrawer;$('dr-close').onclick=closeDrawer;
$('key-reveal').onclick=()=>{S.keyRevealed=!S.keyRevealed;$('dr-key').textContent=S.keyRevealed?S.me.token:'••••••••••••••••••••••••••••••••';$('key-reveal').textContent=S.keyRevealed?'Hide':'Reveal';};
$('key-copy').onclick=()=>copyText(S.me.token);
$('ev-dep-btn').onclick=async()=>{const v=$('ev-dep').value.trim();if(!v)return toast('Paste the voucher first','error');
  try{const r=await api('ev_deposit',{voucher:v});S.me=r.me;meChips();$('ev-dep').value='';toast('Deposited '+r.credited+' EVOTE','success');openDrawer();}catch(e){toast(e.message,'error');}};
$('ev-copy-site').onclick=()=>{const a=S.me&&S.me.evote&&S.me.evote.site;if(a)navigator.clipboard.writeText(a).then(()=>toast('Site address copied','info'));};
$('ev-wd-btn').onclick=async()=>{try{const r=await api('ev_withdraw',{to:$('ev-to').value.trim(),weight:$('ev-w').value.trim()});S.me=r.me;meChips();
  toast('Sent '+r.sent+' EVOTE to your address'+(r.note?' - '+r.note:''),'success');openDrawer();}catch(e){toast(e.message,'error');}};
$('btn-claim').onclick=async()=>{
  try{const r=await api('claim',{username:$('claim-name').value.trim(),password:$('claim-pass').value});
    S.me=r.me;meChips();toast('Account claimed — welcome, '+r.me.name,'gold');$('claim-pass').value='';openDrawer();pollLobby(true);}
  catch(e){toast(e.message,'error');}
};
$('btn-logout').onclick=async()=>{try{const r=await api('logout');S.me=r.me;S.gameId=null;S.game=null;closeDrawer();meChips();show('lobby');toast('Signed out — fresh guest seat issued','info');pollLobby(true);}catch(e){toast(e.message,'error');}};
$('btn-open-auth').onclick=()=>{closeDrawer();openScrim('scrim-auth');};
async function loadHistory(){
  try{
    const r=await api('history',{},false);
    $('dr-games').innerHTML=r.games.length?r.games.map(g=>{
      const res=g.status==='active'?'<span class="res live">live</span>':g.status==='open'?'<span class="res live">open</span>':g.status==='aborted'?'<span class="res D">abort</span>':g.result==='1/2-1/2'?'<span class="res D">½</span>':g.won?'<span class="res W">W</span>':'<span class="res L">L</span>';
      return `<div class="hrow">${res}<span class="vtag ${g.variant}">${VMETA[g.variant].name}</span><span style="min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;flex:1">vs ${esc(g.opp)}</span><span class="ago">${ago(g.at)}</span><button class="btn ghost sm" data-open="${g.id}">${g.status==='active'?'Return':g.status==='open'?'Wait':'View'}</button></div>`;}).join(''):'<div class="empty">No tables yet — set one in the lobby.</div>';
    $('dr-ledger').innerHTML=r.ledger.length?r.ledger.map(l=>`<div class="hrow"><span class="res ${l.delta>=0?'W':'L'}" style="min-width:52px">${l.delta>=0?'+':''}${fmtN(l.delta)}</span><span style="flex:1;color:var(--ivory-dim)">${esc(l.reason)}</span><span class="ago">${ago(l.at)}</span></div>`).join(''):'<div class="empty">No credit moves yet.</div>';
  }catch(e){}
}
document.addEventListener('click',e=>{if(e.target.closest('#drawer [data-open]'))closeDrawer();});
/* auth modal */
document.querySelectorAll('#auth-tabs button').forEach(b=>b.onclick=()=>{
  document.querySelectorAll('#auth-tabs button').forEach(x=>x.classList.toggle('on',x===b));
  $('auth-pass').style.display=b.dataset.t==='pass'?'block':'none';
  $('auth-key').style.display=b.dataset.t==='key'?'block':'none';});
$('btn-login').onclick=async()=>{try{const r=await api('login',{username:$('login-name').value.trim(),password:$('login-pass').value});afterAuth(r);}catch(e){toast(e.message,'error');}};
$('btn-keylogin').onclick=async()=>{try{const r=await api('keylogin',{token:$('login-key').value.trim()});afterAuth(r);}catch(e){toast(e.message,'error');}};
$('login-pass').addEventListener('keydown',e=>{if(e.key==='Enter')$('btn-login').click();});
$('login-key').addEventListener('keydown',e=>{if(e.key==='Enter')$('btn-keylogin').click();});
function afterAuth(r){S.me=r.me;closeScrims();meChips();toast('Welcome back, '+r.me.name,'gold');
  S.gameId=null;S.game=null;
  if(r.me.active_game)openGame(r.me.active_game);else{show('lobby');pollLobby(true);}}
/* invite */
function inviteURL(code){return location.origin+location.pathname+'?join='+code;}
function showInvite(code,joining){$('invite-url').value=inviteURL(code);
  $('invite-sub').textContent=joining?'Anyone with this link takes the open seat. Private tables stay out of the lobby.':'Share this link — friends join the open seat, or spectate a full table.';
  openScrim('scrim-invite');}
$('invite-copy').onclick=()=>copyText($('invite-url').value);
/* scrims */
function openScrim(id){$(id).classList.add('on');document.body.classList.add('lock');}
function closeScrims(){document.querySelectorAll('.scrim').forEach(s=>s.classList.remove('on'));if(!$('drawer').classList.contains('on'))document.body.classList.remove('lock');}
document.querySelectorAll('[data-close]').forEach(b=>b.onclick=closeScrims);
document.querySelectorAll('.scrim').forEach(s=>s.addEventListener('pointerdown',e=>{if(e.target===s)closeScrims();}));
document.addEventListener('keydown',e=>{
  if(e.key==='Escape'){closeScrims();closeDrawer();closePromo();return;}
  if(/INPUT|SELECT|TEXTAREA/.test(e.target.tagName))return;
  if(S.view==='game'&&S.game){
    if(e.key==='f'){$('btn-flip').click();}
    if(!S.game.len)return;
    if(e.key==='ArrowLeft'){e.preventDefault();S.review=Math.max(0,(S.review>=0?S.review:S.game.len)-1);renderGame(null);}
    if(e.key==='ArrowRight'){e.preventDefault();if(S.review>=0){S.review=S.review>=S.game.len-1?-1:S.review+1;renderGame(null);}}
  }
});
/* api docs */
const ENDPOINTS=[
['GET','bootstrap','—','Auto-provisions an encrypted guest session; returns me + CSRF.'],
['POST','claim','username, password','Claim the current guest — keeps rating, EVOTE balance, live game.'],
['POST','login','username, password','Password sign-in.'],['POST','keylogin','token','Restore account from a login key on any device.'],
['POST','logout','—','Clears session, issues a fresh guest.'],['POST','ev_deposit','voucher','Deposit EVOTE (voucher / signed transfer lines to the site address). Claimed accounts only.'],['POST','ev_withdraw','to, weight','Withdraw whole EVOTE to your address.'],
['GET','lobby','chat_since','Open tables, live games (with board), verdicts, leaders, presence, hall chat.'],
['POST','chat','scope: "lobby"|gameId, body','Post chat (600ms rate limit).'],
['POST','create','variant, base(sec), inc(sec), rated, wager (EVOTE), priv, side, opp, level','Open a table or start vs the engine. Wager (EVOTE) is escrowed; house/engine games are free.'],
['POST','join','id | code','Take the open seat (invite code works for private tables); full table → spectate.'],
['POST','cancel','id','Cancel your open table; escrow refunded.'],
['GET','game','id, have, chat_since','State + move slice since have + clocks + legal (your turn) + table chat. Poll ~1s.'],
['POST','move','id, f, t, p, ply, chat_since','f/t: square index or "e2". p: promo q/r/b/n(/k suicide). ply must equal your move count.'],
['POST','claim_win','id','Untimed game, opponent to move and away 24 h: claim the win (<2 plies → abort, refunds). Settled automatically after 72 h.'],['POST','resign','id','Resign (<2 plies → abort, refunds).'],['POST','abort','id','Abort before both sides move.'],
['POST','draw','id, act: offer|accept|decline','Draw negotiation. Engines decline.'],
['POST','rematch','id','Same settings, colours swapped; engine/house accepts instantly.'],
['GET','ranks','—','Top 25 ladder + last 20 verdicts + your rank.'],
['GET','history','—','Your last 15 tables + EVOTE ledger.']];
$('endpoints').innerHTML=ENDPOINTS.map(([m,e,p,d])=>`<div class="endpoint"><span class="m ${m.toLowerCase()}">${m}</span><code>?api=${e}</code><span class="p">${esc(d)}<br><em>${esc(p)}</em></span></div>`).join('');
document.querySelectorAll('.copybtn').forEach(b=>b.onclick=()=>{const pre=$(b.dataset.copy);const txt=pre.innerText.replace(/^copy\n?/,'');copyText(txt);});
/* ═════════ boot ═════════ */
async function boot(){
  soundIcon();buildSquares();
  try{const r=await api('bootstrap',{},false);S.me=r.me;meChips();}
  catch(e){toast('Could not reach the hall server','error');return;}
  const join=new URLSearchParams(location.search).get('join');
  if(join){
    history.replaceState(null,'',location.pathname);
    try{const r=await api('join',{code:join});toast(r.spectate?'Table is full — you are spectating':'You took the seat — good luck!',r.spectate?'info':'gold');openGame(r.id);}
    catch(e){toast(e.message,'error');show('lobby');}
  }else if(S.me.active_game){toast('Restored your live game','gold');openGame(S.me.active_game);}
  else show('lobby');
  pollLobby(true);
  setInterval(()=>pollLobby(),2600);
  setInterval(()=>pollGame(),1200);
  setInterval(()=>{if(S.view==='ranks')pollRanks();},6000);
}
boot();
</script>
</body>
</html>
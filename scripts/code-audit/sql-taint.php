<?php
// sqltaint.php <repo dir> : for each query whose SQL string interpolates variables, classify every variable.
//   HIGH   = taken from request input ($_GET/$_POST/$_REQUEST/$_COOKIE/$_SERVER/php://input/json_decode of input) in the same function and not cleaned
//   PARAM  = a function parameter that is not cleaned in the function (depends on callers)
//   LOW    = anything else not provably clean (DB rows, computed strings)
// Clean = cast to int/float, intval/floatval/abs/sanitize/addslashes/quote/real_escape/htmlspecialchars-free? (no), preg_replace whitelist, in_array whitelist, placeholders.
const CLEANERS = '(?:\(int\)|\(integer\)|\(float\)|\(bool\)|intval|floatval|abs|max|min|round|count|sanitize|addslashes|\w*escape\w*|->quote|quote|preg_replace|ctype_digit|is_numeric|implode\(\s*[\'"],\s*[\'"]?\s*,\s*array_fill|str_repeat|array_fill|date|time|md5|sha1|hash|bin2hex|random_bytes|uniqid|json_encode)';
$root = rtrim($argv[1], '/');
$Q = ['db_query'=>0,'child_db_query'=>0,'db_query_shard'=>1,'child_db_query_shard'=>1,'db_query_prepared'=>0,'child_db_query_prepared'=>0,'db_query_shard_prepared'=>1,'child_db_query_shard_prepared'=>1,'mysqli_query'=>1,'query'=>0,'exec'=>0,'prepare'=>0];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
  $p = $f->getPathname();
  if (substr($p,-4)!=='.php' || preg_match('~/(vendor|node_modules|\.git|tests?|www|platforms)/|/scripts/test~',$p)) continue;
  $src = file_get_contents($p); $t = @token_get_all($src); $n = count($t);
  // function ranges
  $funcs = [];
  for ($i=0;$i<$n;$i++) if (is_array($t[$i]) && $t[$i][0]===T_FUNCTION) {
    $j=$i; while ($j<$n && $t[$j]!=='(') $j++; $ps=$j; $d=0; $params=[];
    for (;$j<$n;$j++){ if($t[$j]==='(')$d++; if($t[$j]===')'){$d--; if(!$d)break;} if(is_array($t[$j])&&$t[$j][0]===T_VARIABLE&&$d===1)$params[]=$t[$j][1]; }
    while ($j<$n && $t[$j]!=='{' && $t[$j]!==';') $j++; if ($t[$j]===';') continue;
    $s=$j; $d=0; for(;$j<$n;$j++){ $c=$t[$j]; if($c==='{'||(is_array($c)&&in_array($c[0],[T_CURLY_OPEN,T_DOLLAR_OPEN_CURLY_BRACES])))$d++; if($c==='}'){$d--; if(!$d)break;} }
    $funcs[] = [$s,$j,$params];
  }
  $text = function($a,$b) use($t){ $o=''; for($k=$a;$k<=$b;$k++) $o.=is_array($t[$k])?$t[$k][1]:$t[$k]; return $o; };
  for ($i=0;$i<$n;$i++) {
    if (!is_array($t[$i]) || $t[$i][0]!==T_STRING || !isset($Q[$t[$i][1]])) continue;
    $name=$t[$i][1]; $pv=$i-1; while($pv>=0&&is_array($t[$pv])&&$t[$pv][0]===T_WHITESPACE)$pv--;
    $meth = $pv>=0&&is_array($t[$pv])&&in_array($t[$pv][0],[T_OBJECT_OPERATOR, defined('T_NULLSAFE_OBJECT_OPERATOR')?T_NULLSAFE_OBJECT_OPERATOR:-1]);
    if (in_array($name,['query','exec','prepare'])&&!$meth) continue;
    if ($pv>=0&&is_array($t[$pv])&&$t[$pv][0]===T_FUNCTION) continue;
    $j=$i+1; while($j<$n&&is_array($t[$j])&&$t[$j][0]===T_WHITESPACE)$j++; if($t[$j]!=='(') continue;
    $ai=$meth?0:$Q[$name]; $d=0; $arg=0; $as=null; $ae=null;
    for($k=$j;$k<$n;$k++){ $c=$t[$k]; if($c==='('||$c==='['||$c==='{'||(is_array($c)&&in_array($c[0],[T_CURLY_OPEN,T_DOLLAR_OPEN_CURLY_BRACES]))){$d++; if($d===1){continue;}}
      if($c===')'||$c===']'||$c==='}'){$d--; if($d===0)break;} if($c===','&&$d===1){$arg++;continue;} if($arg===$ai){ if($as===null)$as=$k; $ae=$k; } }
    if ($as===null) continue;
    $sql = $text($as,$ae);
    // enclosing function
    $fn=null; foreach($funcs as $F) if($F[0]<$i&&$F[1]>$i&&(!$fn||$F[0]>$fn[0]))$fn=$F;
    $body = $fn ? $text($fn[0], $i) : $text(0,$i);
    $params = $fn ? $fn[2] : [];
    // if the SQL arg is a single variable, pull in its assignments (concatenations) from the body
    $expr = $sql;
    if (preg_match('/^\s*(\$\w+)\s*$/',$sql,$m)) {
      preg_match_all('/'.preg_quote($m[1]).'\s*(?:\.?=)\s*(.*?);/s',$body,$mm); $expr = implode(' . ', $mm[1]); if ($expr==='') continue;
    }
    // strip cleaned subexpressions inside the SQL itself
    $e2 = preg_replace('/'.CLEANERS.'\s*\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)/', '', $expr);
    $e2 = preg_replace('/\((?:int|integer|float|bool)\)\s*\$[\w\[\]\'"\->]+/', '', $e2);
    preg_match_all('/\$(\w+)/', $e2, $vm); $vars = array_unique($vm[1]);
    $vars = array_diff($vars, ['this','db','pdo','mysqli','conn']);
    if (!$vars) continue;
    $bad=[]; 
    foreach ($vars as $v) {
      if (preg_match('/^(in|ph|phs|placeholders?|marks|qs|qmarks|holders|ins|in_\w+|\w+_in|\w*placeholders?\w*|\w*_ph)$/i',$v)) continue;
      preg_match_all('/\$'.$v.'\s*(\.?=)(?!=)\s*(.*?);/s', $body, $am, PREG_SET_ORDER);
      $assign = array_map(fn($a)=>$a[2],$am);
      $clean = false;
      foreach ($assign as $a) if (preg_match('/^\s*'.CLEANERS.'/', $a) || preg_match('/^\s*\((?:int|float)\)/',$a) || preg_match('/^\s*[\'"][^\'"$]*[\'"]\s*$/',$a) || preg_match('/^\s*\d+\s*$/',$a) || preg_match('/^\s*in_array\(/',$a) || preg_match('/\?\s*[\'"][A-Za-z_ ,.]*[\'"]\s*:\s*[\'"][A-Za-z_ ,.]*[\'"]\s*$/',$a)) $clean=true; else { $clean=false; }
      // whitelist checks like in_array($v, [...]) / match / switch nearby
      if (preg_match('/in_array\(\s*\$'.$v.'\b/',$body) || preg_match('/match\s*\(\s*\$'.$v.'\b/',$body) || preg_match('/\$'.$v.'\s*=\s*\(int\)/',$body) || preg_match('/\$'.$v.'\s*=\s*intval/',$body) || preg_match('/\$'.$v.'\s*=\s*(?:sanitize|addslashes)/',$body)) $clean=true;
      if (preg_match('/preg_match\(\s*[\'"][^\'"]*\^[^\'"]*\$[\'"]\s*,\s*\$'.$v.'\b/',$body)) $clean=true;
      if ($clean) continue;
      $fromReq = false; foreach ($assign as $a) if (preg_match('/\$_(GET|POST|REQUEST|COOKIE|SERVER|FILES)|php:\/\/input|\$input\b|\$data\b|\$body\b|\$payload\b|\$req\b|\$args\b|\$params\b/',$a)) $fromReq=true;
      $isParam = in_array('$'.$v,$params) && !$assign;
      $bad[$v] = $fromReq ? 'HIGH' : ($isParam ? 'PARAM' : 'LOW');
    }
    if (!$bad) continue;
    $sev = in_array('HIGH',$bad)?'HIGH':(in_array('PARAM',$bad)?'PARAM':'LOW');
    $vs = implode(',', array_map(fn($k,$v)=>"$k:$v", array_keys($bad), $bad));
    printf("%s\t%s:%d\t%s\t%s\t%s\n", $sev, substr($p,strlen($root)+1), $t[$i][2], $name, $vs, substr(preg_replace('/\s+/',' ',$sql),0,200));
  }
}

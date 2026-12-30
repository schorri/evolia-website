<?php
// EVOLIA · Spielidee von schorri
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function failVote($code) { http_response_code($code); echo '{}'; exit; }
$method = $_SERVER['REQUEST_METHOD'];
$choice = $_POST['vote'] ?? '';
if ($method === 'POST') {
    if (($_SERVER['HTTP_X_EVOLIA'] ?? '') !== 'insel' || ($_SERVER['HTTP_ORIGIN'] ?? '') !== 'https://evolia.phi-link.de') failVote(403);
    if (!in_array($choice, ['a','b'], true)) failVote(400);
} elseif ($method !== 'GET') failVote(405);
$fp = @fopen(__DIR__.'/insel-v1.json','c+');
if (!$fp || !flock($fp, LOCK_EX)) failVote(503);
$raw = stream_get_contents($fp);
$data = $raw === '' ? ['a'=>0,'b'=>0] : json_decode($raw,true);
if (!is_int($data['a']??null) || !is_int($data['b']??null)) failVote(503);
$voted = isset($_COOKIE['ev_insel1']);
if ($method === 'POST' && !$voted) $data[$choice]++;
if ($raw === '' || ($method === 'POST' && !$voted)) {
    $out = json_encode($data);
    rewind($fp);
    if (fwrite($fp,$out)!==strlen($out) || !fflush($fp)) failVote(503);
}
fclose($fp);
if ($method === 'POST' && !$voted) {
    setcookie('ev_insel1','1',time()+2592000,'/community/','',true,true);
    $voted=true;
}
echo json_encode(['votes'=>$data,'voted'=>$voted]);
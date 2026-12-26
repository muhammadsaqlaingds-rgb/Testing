<?php
require __DIR__ . '/bootstrap.php';
$empCode = trim((string)($_GET['empCode'] ?? ''));
$date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'] ?? '') ? $_GET['date'] : date('Y-m-d');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#4f46e5">
<meta name="apple-mobile-web-app-capable" content="yes">
<title>User Breaks</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<header class="top">
  <div class="top-in">
    <div class="brand">
      <a class="icon-btn" href="index.php" aria-label="Back to Attendance" style="text-decoration:none">‹</a>
      <span class="logo">☕</span>
      <div>
        <h1 id="title">User Breaks<?= $empCode ? ' · ' . htmlspecialchars($empCode) : '' ?></h1>
        <small id="subtitle">Loading shift &amp; breaks…</small>
      </div>
    </div>
    <div class="datebar">
      <button class="icon-btn" id="prev" aria-label="Previous day">‹</button>
      <input type="date" id="date" value="<?= htmlspecialchars($date) ?>">
      <button class="icon-btn" id="next" aria-label="Next day">›</button>
      <button class="chip-btn" id="today">Today</button>
      <button class="chip-btn" id="allDays">All Days</button>
    </div>
    <label class="search">
      <svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
      <input type="search" id="q" placeholder="Filter by break type, comment, status or date" autocomplete="off">
    </label>
  </div>
</header>

<main>
  <section class="stats" id="stats">
    <div class="stat s-total"><b id="stTotal">0m</b><span id="stTotalLbl">Total (0)</span></div>
    <div class="stat s-present"><b id="stOfficial">0m</b><span>Official</span></div>
    <div class="stat s-warn"><b id="stGeneral">0m</b><span>General</span></div>
    <div class="stat s-absent"><b id="stNamaz">0m</b><span>Namaz</span></div>
  </section>

  <div class="cols"><span>Break</span><span>Start</span><span>End</span><span>Duration</span><span>Status</span><span></span></div>
  <div id="list" class="list"></div>
</main>

<!-- Edit / Delete break sheet -->
<dialog id="modal">
  <div class="grab"></div>
  <div class="sheet-head">
    <div class="avatar" id="mAvatar">☕</div>
    <div class="sh-txt"><h2 id="mTitle">Edit Break</h2><p id="mMeta"></p></div>
    <button class="icon-btn" id="close" aria-label="Close">✕</button>
  </div>

  <section class="pane on">
    <div class="field" style="margin-bottom:10px">
      <span>Break Type</span>
      <div class="seg" id="mType"></div>
    </div>
    <div class="field-row">
      <label class="field in"><span>Break Start</span><input type="datetime-local" step="1" id="mStart"></label>
      <label class="field out"><span>Break End</span><input type="datetime-local" step="1" id="mEnd"></label>
    </div>
    <div class="field" style="margin-bottom:10px">
      <span>Status</span>
      <div class="seg" id="mStatus">
        <button data-v="Closed">Closed</button>
        <button data-v="Open">Open</button>
      </div>
    </div>
    <label class="field" style="margin-bottom:10px">
      <span>Comment</span>
      <input type="text" id="mComment" placeholder="Break comment">
    </label>
    <p class="hint">Calculated duration: <strong id="mDuration">0.00 min</strong></p>
    <div class="btns">
      <button class="btn danger" id="deleteBreak">🗑 Delete break</button>
      <button class="btn primary" id="saveBreak">Save break</button>
    </div>
  </section>
</dialog>

<div id="toast"></div>
<script>
window.CSRF = <?= json_encode($_SESSION['csrf']) ?>;
window.EMP_CODE = <?= json_encode($empCode) ?>;
</script>
<script src="assets/js/breaks.js"></script>
</body>
</html>

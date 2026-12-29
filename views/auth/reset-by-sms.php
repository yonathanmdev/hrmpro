<?php /* AuthController::showResetBySms renders phone/OTP verification; verify-reset-otp issues the password reset step. */ $nonce = $GLOBALS['nonce'] ?? ''; ?>
<!DOCTYPE html>
<html lang="am">
<head>
    <link rel="stylesheet" media="screen" href="<?= htmlspecialchars(rtrim($_ENV['BASE_URL'] ?? '', '/') . '/public/plugins/fontawesome-free/css/all.min.css', ENT_QUOTES, 'UTF-8') ?>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>የይለፍ ቃል መቀየሪያ ኮድ</title>
    <style nonce="<?= htmlspecialchars($nonce) ?>">
        * { box-sizing: border-box; }
        body { margin:0; font-family:"Noto Sans Ethiopic","Segoe UI",Arial,sans-serif;
               background:linear-gradient(135deg,#f4f7fb,#eef3f9,#f8fafc); color:#1f2937; }
        .wrap { min-height:100vh; display:flex; align-items:center; justify-content:center; padding:40px 16px; }
        .box { width:100%; max-width:460px; }
        h1 { text-align:center; font-size:25px; margin:0 0 8px; color:#172033; }
        p.sub { text-align:center; color:#6b7280; font-size:14px; line-height:1.7; margin:0 0 24px; }
        .card { background:#fff; border:1px solid #e5e7eb; border-radius:18px;
                box-shadow:0 15px 40px rgba(15,23,42,.08); padding:38px; }
        label { display:block; margin-bottom:8px; font-size:14px; font-weight:600; color:#374151; }
        input { width:100%; height:48px; border:1px solid #d1d5db; border-radius:10px;
                padding:0 12px; font-size:15px; margin-bottom:20px; outline:none; }
        input:focus { border-color:#86b7fe; }
        #otp { letter-spacing:6px; text-align:center; font-size:20px; }
        button { width:100%; height:50px; border:0; border-radius:10px; background:#0d6efd;
                 color:#fff; font-size:14px; font-weight:600; cursor:pointer; }
        button:disabled { opacity:.55; cursor:not-allowed; }
        #msg { margin-top:16px; color:#b42318; font-size:13px; text-align:center; min-height:18px; }
        .back { text-align:center; margin-top:18px; font-size:13px; }
    </style>
</head>
<body>
<div class="wrap"><main class="box">
    <h1>የይለፍ ቃል መቀየሪያ ኮድ</h1>
    <p class="sub">ስልክ ቁጥርዎን እና በSMS የደረስዎትን ባለ 6 አሃዝ ኮድ ያስገቡ።</p>

    <section class="card">
        <label for="phone">ስልክ ቁጥር</label>
        <input id="phone" inputmode="tel" placeholder="09XXXXXXXX" autocomplete="tel">

        <label for="otp">ኮድ</label>
        <input id="otp" inputmode="numeric" maxlength="6" placeholder="------" autocomplete="one-time-code">

        <button id="verify"><i class="fas fa-check-circle mr-1" aria-hidden="true"></i> አረጋግጥ</button>
        <div id="msg" role="alert"></div>
    </section>

    <div class="back"><a href="<?= rtrim($_ENV['BASE_URL'] ?? '', '/') ?>/login">← ወደ መግቢያ ተመለስ</a></div>
</main></div>

<script nonce="<?= htmlspecialchars($nonce) ?>">
const btn = document.getElementById('verify'), msg = document.getElementById('msg');

function submitCode() {
    if (btn.disabled) return;
    msg.textContent = '';
    btn.disabled = true;
    fetch('<?= rtrim($_ENV['BASE_URL'] ?? '', '/') ?>/verify-reset-otp', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            phone: document.getElementById('phone').value,
            otp:   document.getElementById('otp').value
        })
    })
    .then(r => r.json())
    .then(d => {
        if (d.status === 'success') window.location = d.redirect;
        else { msg.textContent = d.message; btn.disabled = false; }
    })
    .catch(() => { msg.textContent = 'የኔትወርክ ስህተት።'; btn.disabled = false; });
}

btn.addEventListener('click', submitCode);
document.getElementById('otp').addEventListener('keydown', e => { if (e.key === 'Enter') submitCode(); });
</script>
</body>
</html>

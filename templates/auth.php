<?php

/**
 * Login / first-time password page. Variables: $mode ('setup'|'login'), $error (?string), $minLength.
 */
$h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $mode === 'setup' ? 'Passwort festlegen' : 'Anmelden' ?> - Stackwart</title>
<style>
  body { font-family: -apple-system, Segoe UI, Roboto, sans-serif; background: #fafafa; color: #1a1a1a; margin: 0; display: flex; min-height: 100vh; align-items: center; justify-content: center; }
  .card { background: #fff; border: 1px solid #e3e3e3; border-radius: 10px; padding: 1.6rem 2rem; width: 100%; max-width: 380px; margin: 1rem; }
  .card img { display: block; height: 56px; width: auto; margin: 0 auto 1rem; }
  h1 { font-size: 1.3rem; margin: 0 0 0.6rem; }
  label { display: block; margin: 0.8rem 0 0.2rem; font-size: 0.9rem; }
  input[type="password"] { width: 100%; box-sizing: border-box; padding: 0.5rem; border: 1px solid #ccc; border-radius: 4px; font: inherit; }
  button { margin-top: 1.2rem; width: 100%; padding: 0.6rem; border: 0; border-radius: 4px; background: #1a5ba1; color: #fff; font: inherit; cursor: pointer; }
  .error { background: #fde0e0; color: #a11; padding: 0.6rem 0.8rem; border-radius: 6px; margin: 0.8rem 0; font-size: 0.9rem; }
  .muted { color: #777; font-size: 0.85rem; }
</style>
</head>
<body>
<form class="card" method="post" autocomplete="off">
  <img src="assets/tmh-logo.jpg" alt="TMH Media">
  <p class="muted"><strong>Stackwart</strong> &ndash; Updates für Windows-Nutzer mit Docker Desktop und lokaler KI, ohne Linux-Kenntnisse</p>
  <?php if ($mode === 'setup'): ?>
    <h1>Passwort festlegen</h1>
    <p class="muted">Das Dashboard kann Container ersetzen und hat Zugriff auf Docker. Bevor es benutzt werden kann, braucht es ein Passwort (mindestens <?= (int) $minLength ?> Zeichen).</p>
  <?php else: ?>
    <h1>Anmelden</h1>
  <?php endif; ?>

  <?php if ($error !== null): ?><div class="error"><?= $h($error) ?></div><?php endif; ?>

  <input type="hidden" name="action" value="<?= $mode === 'setup' ? 'setup-password' : 'login' ?>">
  <label for="password">Passwort</label>
  <input type="password" id="password" name="password" required autofocus autocomplete="<?= $mode === 'setup' ? 'new-password' : 'current-password' ?>">
  <?php if ($mode === 'setup'): ?>
    <label for="confirm">Passwort wiederholen</label>
    <input type="password" id="confirm" name="confirm" required autocomplete="new-password">
  <?php endif; ?>
  <button type="submit"><?= $mode === 'setup' ? 'Passwort speichern' : 'Anmelden' ?></button>
</form>
</body>
</html>

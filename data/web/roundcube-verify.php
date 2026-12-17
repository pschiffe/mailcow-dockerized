<?php

// Mailcow sets this FastCGI parameter only on the loopback auth listener.
// A client-supplied HTTP header cannot set it.
if (($_SERVER['SOGO_AUTH_INTERNAL'] ?? '') !== '1') {
  http_response_code(404);
  exit;
}

require_once __DIR__ . '/inc/vars.inc.php';
if (file_exists(__DIR__ . '/inc/vars.local.inc.php')) {
  require_once __DIR__ . '/inc/vars.local.inc.php';
}
require_once __DIR__ . '/inc/sessions.inc.php';
require_once __DIR__ . '/inc/functions.roundcube.inc.php';

$username = roundcube_sso_owner();
if ($username === null || roundcube_sso_pending()) {
  http_response_code(401);
  exit;
}

try {
  $pdo = new PDO(
    $database_type . ':unix_socket=' . $database_sock . ';dbname=' . $database_name,
    $database_user,
    $database_pass,
    [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      PDO::ATTR_EMULATE_PREPARES => false,
    ]
  );
  if (!roundcube_sso_apply_mailbox_policy($pdo, $username) || !roundcube_sso_validate_oidc_session($pdo)) {
    http_response_code(401);
    exit;
  }
} catch (RoundcubeFreshLoginRequired $e) {
  // auth_request cannot relay a rotated cookie. Revoke the old server-side session.
  session_destroy();
  http_response_code(401);
  exit;
} catch (RoundcubeOidcLoginRequired $e) {
  http_response_code(401);
  exit;
} catch (PDOException | RoundcubeOidcUnavailable $e) {
  error_log('Roundcube SSO eligibility verification unavailable');
  http_response_code(503);
  exit;
}

// Match Roundcube's login_lc=2 for both session binding and logout.
$username = strtolower($username);
$password = roundcube_sso_password();
header("X-User: $username");
header('X-Auth: Basic ' . base64_encode("$username:$password"));
header('X-Auth-Type: Basic');

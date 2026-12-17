<?php

$ALLOW_ADMIN_EMAIL_LOGIN = (preg_match(
  "/^([yY][eE][sS]|[yY])+$/",
  $_ENV["ALLOW_ADMIN_EMAIL_LOGIN"]
));

$session_var_user_allowed = 'sogo-sso-user-allowed';
$session_var_pass = 'sogo-sso-pass';

// only the internal nginx auth_request loopback (127.0.0.1:65510) sets this;
// external clients can never supply it (bare fastcgi param, not an HTTP header)
$is_internal_auth = (($_SERVER['SOGO_AUTH_INTERNAL'] ?? '') === '1');

// Determine service type for protocol access check
$service = 'NONE';
if ($is_internal_auth) {
  $original_uri = $_SERVER['HTTP_X_ORIGINAL_URI'] ?? '';
  // match the path nginx routes on
  $route_path = preg_replace('#/{2,}#', '/', rawurldecode(explode('?', $original_uri, 2)[0]));
  if (preg_match('#(^|/)\.\.?(/|$)#', $route_path) === 1) {
    header('HTTP/1.0 401 Unauthorized');
    echo 'Invalid login';
    exit;
  }
  if (preg_match('#^/SOGo/dav(/|$)#', $route_path) === 1) {
    $service = 'DAV';
  }
  elseif (preg_match('#^(/SOGo)?/Microsoft-Server-ActiveSync(/|$)#', $route_path) === 1) {
    $service = 'EAS';
  }
  elseif (preg_match('#^/rc(/|$)#', $route_path) === 1) {
    $service = 'ROUNDCUBE';
  }
}

// Roundcube accepts only a completed mailbox-owner session. This branch must
// precede Basic auth so client credentials can never reach check_login().
if ($service === 'ROUNDCUBE') {
  require_once $_SERVER['DOCUMENT_ROOT'] . '/inc/vars.inc.php';
  if (file_exists($_SERVER['DOCUMENT_ROOT'] . '/inc/vars.local.inc.php')) {
    include_once $_SERVER['DOCUMENT_ROOT'] . '/inc/vars.local.inc.php';
  }
  require_once $_SERVER['DOCUMENT_ROOT'] . '/inc/sessions.inc.php';
  require_once $_SERVER['DOCUMENT_ROOT'] . '/inc/functions.roundcube.inc.php';

  $username = $_SESSION['mailcow_cc_username'] ?? '';
  $allowed_users = $_SESSION[$session_var_user_allowed] ?? null;
  $pending_fields = [
    'pending_tfa_setup',
    'pending_pw_update',
    'pending_mailcow_cc_username',
    'pending_mailcow_cc_role',
    'pending_tfa_methods',
  ];
  $has_pending_state = false;
  foreach ($pending_fields as $field) {
    if (!empty($_SESSION[$field])) {
      $has_pending_state = true;
      break;
    }
  }

  $session_is_allowed = (
    ($_SESSION['mailcow_cc_role'] ?? '') === 'user' &&
    empty($_SESSION['dual-login']) &&
    filter_var($username, FILTER_VALIDATE_EMAIL) !== false &&
    is_array($allowed_users) &&
    in_array($username, $allowed_users, true) &&
    !$has_pending_state
  );
  if ($session_is_allowed) {
    // Recheck current eligibility: the mailbox may have changed since login.
    try {
      $pdo = new PDO(
        $database_type . ":unix_socket=" . $database_sock . ";dbname=" . $database_name,
        $database_user,
        $database_pass,
        [
          PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
          PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
          PDO::ATTR_EMULATE_PREPARES => false,
        ]
      );
      $session_is_allowed = roundcube_sso_apply_mailbox_policy($pdo, $username) &&
        roundcube_sso_validate_oidc_session($pdo) &&
        empty($_SESSION['pending_pw_update']);
    }
    catch (RoundcubeOidcLoginRequired $e) {
      $session_is_allowed = false;
    }
    catch (PDOException | RoundcubeOidcUnavailable $e) {
      error_log('Roundcube SSO eligibility verification unavailable');
      http_response_code(503);
      exit;
    }
  }
  if ($session_is_allowed) {
    $password = @file_get_contents('/etc/sogo-sso/sogo-sso.pass');
    if ($password === false || $password === '') {
      http_response_code(503);
      exit;
    }
    header("X-User: $username");
    header('X-Auth: Basic ' . base64_encode("$username:$password"));
    header('X-Auth-Type: Basic');
    exit;
  }

  http_response_code(401);
  exit;
}

// Only DAV and EAS accept Basic credentials.
elseif (($service === 'DAV' || $service === 'EAS') && isset($_SERVER['PHP_AUTH_USER'])) {
  // load prerequisites only when required
  require_once $_SERVER['DOCUMENT_ROOT'] . '/inc/prerequisites.inc.php';

  $username = $_SERVER['PHP_AUTH_USER'];
  $password = $_SERVER['PHP_AUTH_PW'];

  $login_check = check_login($username, $password, array('service' => $service));
  if ($login_check === 'user') {
    header("X-User: $username");
    header("X-Auth: Basic ".base64_encode("$username:$password"));
    header("X-Auth-Type: Basic");
    exit;
  } else {
    header('HTTP/1.0 401 Unauthorized');
    echo 'Invalid login';
    exit;
  }
}
// check permissions and redirect for direct GET ?login=xy requests
elseif (isset($_GET['login'])) {
  // load prerequisites only when required
  require_once $_SERVER['DOCUMENT_ROOT'] . '/inc/prerequisites.inc.php';
  // check if dual_login is active
  $is_dual = (!empty($_SESSION["dual-login"]["username"])) ? true : false;
  // check permissions (if dual_login is active, deny sso when acl is not given)
  $login = html_entity_decode(rawurldecode($_GET["login"]));
  if (isset($_SESSION['mailcow_cc_role']) &&
    (($_SESSION['acl']['login_as'] == "1" && $ALLOW_ADMIN_EMAIL_LOGIN !== 0) || ($is_dual === false && $login == $_SESSION['mailcow_cc_username']))) {
    if (filter_var($login, FILTER_VALIDATE_EMAIL)) {
      if (user_get_alias_details($login) !== false) {
        // enforce tenant boundary
        if (!hasMailboxObjectAccess($_SESSION['mailcow_cc_username'], $_SESSION['mailcow_cc_role'], $login)) {
          header("Location: /");
          exit;
        }
        // Block SOGo access if pending actions (2FA setup, password update)
        if (!empty($_SESSION['pending_tfa_setup']) || !empty($_SESSION['pending_pw_update'])) {
          header("Location: /");
          exit;
        }
        // register username in session
        $_SESSION[$session_var_user_allowed][] = $login;
        // set dual login
        if ($_SESSION['acl']['login_as'] == "1" && $ALLOW_ADMIN_EMAIL_LOGIN !== 0 && $is_dual === false && $_SESSION['mailcow_cc_role'] != "user"){
          $_SESSION["dual-login"]["username"] = $_SESSION['mailcow_cc_username'];
          $_SESSION["dual-login"]["role"]     = $_SESSION['mailcow_cc_role'];
          $_SESSION['mailcow_cc_username']    = $login;
          $_SESSION['mailcow_cc_role']        = "user";
        }
        // update sasl logs
        $stmt = $pdo->prepare("REPLACE INTO sasl_log (`service`, `app_password`, `username`, `real_rip`) VALUES ('SSO', 0, :username, :remote_addr)");
        $stmt->execute(array(
          ':username' => $login,
          ':remote_addr' => ($_SERVER['HTTP_X_REAL_IP'] ?? $_SERVER['REMOTE_ADDR'])
        ));
        // redirect to sogo (sogo will get the correct credentials via nginx auth_request
        header("Location: /SOGo/so/");
        exit;
      }
    }
  }
  header("Location: /");
  exit;
}
// only check for admin-login on sogo GUI requests
elseif ($is_internal_auth && $service == 'NONE') {
  // this is an nginx auth_request call, we check for existing sogo-sso session variables
  require_once $_SERVER['DOCUMENT_ROOT'] . '/inc/vars.inc.php';
  if (file_exists($_SERVER['DOCUMENT_ROOT'] . '/inc/vars.local.inc.php')) {
    include_once $_SERVER['DOCUMENT_ROOT'] . '/inc/vars.local.inc.php';
  }
  require_once $_SERVER['DOCUMENT_ROOT'] . '/inc/sessions.inc.php';

  $email_list = array(
      ($_SESSION['mailcow_cc_username'] ?? ''),     // Current user
      ($_SESSION["dual-login"]["username"] ?? ''),  // Dual login user
  );
  foreach($email_list as $email) {
    // check if this email is in session allowed list
    if (
        !empty($email) &&
        filter_var($email, FILTER_VALIDATE_EMAIL) &&
        is_array($_SESSION[$session_var_user_allowed]) &&
        in_array($email, $_SESSION[$session_var_user_allowed]) &&
        !$_SESSION['pending_pw_update'] &&
        !$_SESSION['pending_tfa_setup']
    ) {
      $username = $email;
      $password = file_get_contents("/etc/sogo-sso/sogo-sso.pass");
      header("X-User: $username");
      header("X-Auth: Basic ".base64_encode("$username:$password"));
      header("X-Auth-Type: Basic");
      exit;
    }
  }
}

// the SOGo web UI is only reachable through the mailcow login
if ($is_internal_auth && $service == 'NONE') {
  header('HTTP/1.0 403 Forbidden');
  exit;
}

// DAV and EAS without credentials get the Basic auth challenge from SOGo
header("X-User: ");
header("X-Auth: ");
header("X-Auth-Type: ");

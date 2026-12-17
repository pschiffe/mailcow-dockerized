<?php

// Mailcow's bootstrap processes POST logout before checking the session owner.
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
  header('Allow: GET');
  http_response_code(405);
  exit;
}

require_once $_SERVER['DOCUMENT_ROOT'] . '/inc/prerequisites.inc.php';

$action = $_GET['action'] ?? '';
if (!in_array($action, ['login', 'reauth', 'logout'], true)) {
  http_response_code(404);
  exit;
}

$username = roundcube_sso_owner();
$pending = roundcube_sso_pending();

if ($action === 'logout') {
  if ($username === null || $pending || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') !== 'same-origin') {
    http_response_code(403);
    exit;
  }
  clear_session();
  header('Location: /');
  exit;
}

if ($username !== null) {
  try {
    $mailbox_is_allowed = roundcube_sso_apply_mailbox_policy($pdo, $username);
    if ($mailbox_is_allowed && !roundcube_sso_validate_oidc_session($pdo)) {
      header('Location: /');
      exit;
    }
  }
  catch (RoundcubeFreshLoginRequired $e) {
    clear_session();
    // Start the return flow in a new, anonymous session.
    header('Location: /roundcube-auth.php?action=login');
    exit;
  }
  catch (RoundcubeOidcLoginRequired $e) {
    if (($_SESSION['roundcube-reauth'] ?? null) === 'no-refresh-token') {
      http_response_code(403);
      header('Content-Type: text/html; charset=utf-8');
      exit('Roundcube requires a refresh token. Ask your administrator to enable refresh-token issuance for the mailcow OIDC client, then sign in again. You can still <a href="/user">return to mailcow</a>.');
    }
    if ($action === 'reauth') {
      $_SESSION['roundcube-reauth'] = 'pending';
      header('Location: /?iam_sso=1');
      exit;
    }
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    exit('Roundcube needs a fresh identity-provider login. <a href="/roundcube-auth.php?action=reauth">Sign in again</a> or <a href="/user">return to mailcow</a>.');
  }
  catch (PDOException | RoundcubeOidcUnavailable $e) {
    error_log('Roundcube SSO eligibility verification unavailable');
    http_response_code(503);
    exit;
  }
  if (!$mailbox_is_allowed) {
    http_response_code(403);
    exit('Roundcube access is no longer available for this mailbox.');
  }
  if (!$pending) {
    roundcube_sso_password();
    unset($_SESSION['roundcube-sso-return']);
    header('Location: /rc/');
    exit;
  }
}

if (empty($_SESSION['mailcow_cc_role']) || ($username !== null && $pending)) {
  $_SESSION['roundcube-sso-return'] = true;
} else {
  unset($_SESSION['roundcube-sso-return']);
}

header('Location: /');
exit;

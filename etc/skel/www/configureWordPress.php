<?php
/** Configure's customer-owned WordPress card. No Docker calls on a page load or status poll. */

/** Use the same service (never cluster) permalink as Welcome, ignoring request host and form fields. */
function pmssWordPressHost($home)
{
    $id = pmssConfigureBillingIdRead($home);
    return $id === '' ? '' : substr(hash('sha256', 'mcx.fi:service:'.ltrim($id, '0')), 0, 16).'.mcx.fi';
}

/** Bound an interrupted worker's busy indication to its timeout. */
function pmssWordPressState($home)
{
    $file = $home.'/.pmss-wordpress/status';
    $state = trim(pmssConfigureFileRead($file, 24));
    if ($state === 'installing' && @filemtime($file) < time() - 910) return 'timeout';
    return $state;
}

/** Called only after the Configure POST, XHR and account password checks. */
function pmssWordPressAction($home, $action, $request, $ops)
{
    $base = $home.'/.pmss-wordpress';
    $failure = array('ok' => false, 'status' => 409, 'message' => 'WordPress setup is unavailable. Check your account files.');
    if (is_link($base)) return $failure;
    $state = pmssWordPressState($home);
    if ($action === 'wordpressShowLogin') {
        $file = $base.'/admin';
        clearstatcache(true, $file);
        if ($state !== 'ready' || @fileowner($file) !== posix_geteuid() || (@fileperms($file) & 0777) !== 0600) return $failure;
        $password = pmssConfigureFileRead($file, 49);
        if (!preg_match('/^[a-f0-9]{48}\n$/D', $password)) return $failure;
        return array('ok' => true, 'status' => 200, 'message' => trim($password));
    }
    $host = pmssWordPressHost($home);
    $worker = $home.'/bin/wordpress/install.sh';
    // Bind consent to the address displayed before submission. Never pass the account password.
    if ($action !== 'wordpressInstall' || $host === '' || ($request['publish'] ?? '') !== $host
        || $state === 'ready' || $state === 'installing' || !is_file($worker) || is_link($worker)
        || (!is_dir($base) && !@mkdir($base, 0700)) || !@chmod($base, 0700)
        || !pmssConfigureFileWrite($base.'/status', "installing\n")) return $failure;

    $run = $ops['run'] ?? 'pmssFrontendShellExec';
    $cmd = 'umask 077 && cd '.escapeshellarg($home).' && HOME='.escapeshellarg($home)
        .' nohup /usr/bin/setsid timeout --kill-after=5s 900s bash '.escapeshellarg($worker)
        .' --publish '.escapeshellarg($host).' </dev/null >/dev/null 2>&1 & echo $!';
    if (preg_match('/^[1-9][0-9]*$/D', trim((string) $run($cmd)))) {
        return array('ok' => true, 'status' => 202, 'message' => 'Installing WordPress. You can leave this page.');
    }
    pmssConfigureFileWrite($base.'/status', "files\n");
    return $failure;
}

/** Keep the install, progress and first-login states in the same card. */
function pmssWordPressCard($home)
{
    $host = pmssWordPressHost($home);
    if ($host === '') return '<p>This account does not have a service permalink yet.</p>';
    $url = 'https://'.$host.'/blog/';
    $state = pmssWordPressState($home);
    $password = '<label>Account password <input type="password" autocomplete="current-password" id="wp-password" data-pmss-clear></label>';
    if ($state === 'installing') {
        return '<p role="status">Installing WordPress and MariaDB. You can leave this page.</p>'
            .'<script>setTimeout(function poll(){$.getJSON("configure.php?wordpressStatus=1").done(function(r){'
            .'if(!r.installing){location.reload();return;}setTimeout(poll,4000);}).fail(function(){setTimeout(poll,8000);});},4000);</script>';
    }
    if ($state === 'ready') {
        return '<p><a target="_blank" rel="noopener noreferrer" href="'.$url.'">View blog</a> · '
            .'<a target="_blank" rel="noopener noreferrer" href="'.$url.'wp-admin/">WordPress admin</a></p>'
            .'<p>Sign in as <b>blogowner</b>. Change the initial password and set your email after login.</p>'
            .$password.' <button type="button" id="wp-show">Show initial password</button> <code id="wp-secret"></code>'
            .'<script>$("#wp-show").on("click",function(){var p=$("#wp-password");$("#wp-secret").text("");'
            .'$.post("configure.php",{action:"wordpressShowLogin",password:p.val()}).done(function(r){$("#wp-secret").text(r.message);})'
            .'.fail(function(r){pmssConfigureNotice((r.responseJSON||{}).message||"Login unavailable.",true);});p.val("");});</script>';
    }
    $messages = array(
        'https' => 'HTTPS is not ready. Request a certificate below, wait for it to activate, then retry.',
        'occupied' => 'The blog path or proxy file is already in use. Your files were left in place.',
        'docker' => 'Rootless Docker or Docker Compose is unavailable. Contact support if this persists.',
        'database' => 'The containers did not start. Check your disk and file quotas, then retry.',
        'bootstrap' => 'WordPress did not confirm the administrator. Contact support if retrying fails.',
        'route' => 'The public login page did not respond. Check your web server settings and retry.',
    );
    return ($state === '' ? '' : '<p role="alert">'.($messages[$state] ?? 'Setup did not finish. Check your quota and retry.').'</p>')
        .'<p>Publish a WordPress blog with its own MariaDB at <strong>'.$url.'</strong>. '
        .'Anyone can read it and keep copies. Existing files in /blog/ are never replaced.</p>'
        .'<p>You need <a href="#https">HTTPS for your public folder</a>. This button does not request a certificate.</p>'
        .$password.' <button type="button" onclick="pmssConfigureSend(\'wordpressInstall\',{publish:\''.$host
        .'\',password:document.getElementById(\'wp-password\').value})">Install WordPress and publish</button>';
}

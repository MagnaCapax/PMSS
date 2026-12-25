<?php
/** Pure lighttpd proxy-rule rendering. @license GPL-3.0-only */

/**
 * Render one proxy conditional with the caller's existing authentication and header policy.
 *
 * The target is a loopback port, or a string for a unix socket path.
 *
 * @param int|string $target
 */
function pmssLighttpdProxyRuleFragment(
    string $pattern,
    $target,
    array $pathMap = [],
    bool $disableAuth = false,
    bool $forwardForwardedHeaders = false,
    bool $injectZeroContentLengthOnEmptyPost = false,
    bool $preserveRequestHostHeader = false,
    bool $stripAuthorization = false,
    string $forwardedProtoHeader = '',
    string $bearerSessionLogin = ''
): string {
    $fragment = '$HTTP["url"] =~ "'.$pattern."\" {\n";
    if ($disableAuth) {
        $fragment .= "  auth.require = ()\n";
    }
    if ($bearerSessionLogin !== '') {
        // Bearer-token app behind the panel login (ADR 0111, 2026-12-24; shape of the ADR 0087 amendment 2026-11-05).
        // The zone's auth.require stays. A cached panel Basic credential is removed after authentication. A Bearer
        // request without the session cookie is refused here, by mod_access, before mod_auth can answer with a Basic
        // challenge; the cookie only skips this refusal, the gate still has to verify the session. A browser
        // navigation without the cookie goes to the sign-in page, because a browser that cached the panel Basic
        // credential never meets the gate's own redirect (a 302: a permanent redirect would outlive the sign-in). The cookie name is the Lua gate's (panelSessionGate.lua).
        $fragment .= '  $REQUEST_HEADER["Authorization"] =~ "^Basic " {'."\n"
            .'    setenv.set-request-header = ( "Authorization" => "" )'."\n  }\n"
            .'  $REQUEST_HEADER["Authorization"] =~ "^Bearer " {'."\n"
            .'    $REQUEST_HEADER["Cookie"] !~ "(^|; *)pmss_panel_session=" {'."\n"
            .'      url.access-deny = ( "" )'."\n    }\n  }\n"
            .'  $REQUEST_HEADER["Cookie"] !~ "(^|; *)pmss_panel_session=" {'."\n"
            .'    $REQUEST_HEADER["Accept"] =~ "text/html" {'."\n"
            .'      url.redirect-code = 302'."\n"
            .'      url.redirect = ( "" => "'.$bearerSessionLogin.'" )'."\n    }\n  }\n";
    } elseif ($stripAuthorization && $disableAuth) {
        // Ungated route that has its own login (Deluge): only a Basic header is removed before the proxy.
        $fragment .= '  $REQUEST_HEADER["Authorization"] =~ "^Basic " {'."\n"
            .'    setenv.set-request-header = ( "Authorization" => "" )'."\n  }\n";
    } elseif ($stripAuthorization) {
        // Keep panel Basic credentials out of the app's independent login.
        $fragment .= '  setenv.set-request-header = ( "Authorization" => "" )'."\n";
    }
    if ($forwardedProtoHeader !== '') {
        // Older mod_proxy replaces X-Forwarded-Proto with the pre-extforward scheme.
        // Overwrite client values using only the scheme accepted by mod_extforward.
        // A nested setenv map replaces its parent's map; retain credential stripping.
        foreach (['http', 'https'] as $scheme) {
            $fragment .= '  $HTTP["scheme"] == "'.$scheme."\" {\n"
                .'    setenv.set-request-header = ( "'.$forwardedProtoHeader.'" => "'.$scheme.'"'
                .($stripAuthorization ? ', "Authorization" => ""' : '').' )'."\n  }\n";
        }
    }
    if ($injectZeroContentLengthOnEmptyPost) {
        $fragment .= '  $HTTP["request-method"] == "POST" {'."\n"
            .'    $REQUEST_HEADER["Content-Length"] == "" {'."\n"
            .'      setenv.set-request-header = ( "Content-Length" => "0" )'."\n"
            .'    }'."\n"
            .'  }'."\n";
    }

    $backend = is_string($target)
        ? "\"socket\" => \"{$target}\""
        : "\"host\" => \"127.0.0.1\",\n    \"port\" => {$target}";
    $fragment .= "  proxy.server = ( \"\" => ( (\n    {$backend}\n  ) ) ),\n";
    if ($preserveRequestHostHeader) {
        // qBittorrent validates Host/Origin against the browser-visible origin.
        $fragment .= "  proxy.replace-http-host = \"disable\"\n";
    }
    if ($forwardForwardedHeaders) {
        $fragment .= "  proxy.forwarded = ( \"for\" => 1,\n                      \"host\" => 1,\n                      \"by\" => 1\n  )";
        $fragment .= ",\n";
    }
    $fragment .= "  proxy.header = (\n      \"upgrade\" => \"enable\"";
    if ($pathMap !== []) {
        $mappings = [];
        foreach ($pathMap as $source => $target) {
            $mappings[] = '         "'.$source.'"'.(substr($source, -1) === '/' ? '  ' : ' ').'=> "'.$target.'"';
        }
        $fragment .= ",\n      \"map-urlpath\" => (\n".implode(",\n", $mappings)."\n       )";
    }
    $fragment .= "\n  )\n";

    return $fragment.'}';
}

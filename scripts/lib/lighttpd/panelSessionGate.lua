-- PMSS opt-in panel session-cookie gate for per-user lighttpd.
-- Return nil to delegate to the existing htpasswd Basic auth path.

local COOKIE_NAME = "pmss_panel_session"
local STRIP_FLAG = "PMSS_PANEL_STRIP"
local SESSION_FILE = "panel-session"
local LOGIN_SCRIPT = "panelSessionLogin.php"
local LOGOUT_SCRIPT = "panelSessionLogout.php"
local ABSOLUTE_LIFETIME = 28800
local IDLE_TIMEOUT = 1800
local SEEN_REFRESH_INTERVAL = 60

local req_env = lighty.req_env or (lighty.r and lighty.r.req_env) or {}

local function request_header(name)
    local request = lighty.request or {}
    return request[name] or request[string.lower(name)] or ""
end

local function request_path()
    local env = lighty.env or {}
    local path = env["uri.path"] or env["request.uri"] or ""
    return (path:gsub("%?.*$", ""))
end

local function panel_user(path)
    -- Lua patterns have no alternation and $ anchors only as the final character, so the
    -- old "($|/)" group matched the literal text "$|/" and never a real path. Match the
    -- two real shapes explicitly: a trailing-slash prefix, or the bare "/user-<name>".
    local user = path:match("^/user%-([a-z][a-z0-9]*)/") or path:match("^/user%-([a-z][a-z0-9]*)$")
    if not user or #user > 8 then
        return nil
    end
    return user
end

local function log_event(user, auth, detail)
    print("pmss panelSession user=" .. user .. " auth=" .. auth .. " detail=" .. detail)
end

local function set_remote_user(user, auth)
    req_env["REMOTE_USER"] = user
    req_env["PMSS_PANEL_AUTH"] = auth
end

local function valid_hex(value, length)
    return type(value) == "string" and #value == length and value:match("^[0-9a-f]+$") ~= nil
end

-- A Cookie header is client input of up to the server's header limit: it is read in one pass, with plain finds and
-- no pattern that can backtrack over a long run of spaces.
local function cookie_value(header, name)
    for part in string.gmatch(header or "", "([^;]+)") do
        local equals = string.find(part, "=", 1, true)
        local first = string.find(part, "%S")
        if equals ~= nil and first ~= nil and first < equals and string.sub(part, first, equals - 1) == name then
            return string.sub(part, equals + 1)
        end
    end
    return nil
end

-- The text without its leading and trailing whitespace, in one pass over it.
local function trimmed(text)
    local first = string.find(text, "%S")
    if first == nil then
        return ""
    end
    local last = #text
    while last > first and string.find(string.sub(text, last, last), "%s") do
        last = last - 1
    end
    return string.sub(text, first, last)
end

-- The gate consumes its own cookie: the pair never reaches an app behind the panel, which keeps its own cookies.
local function forward_without_session_cookie(header)
    if header == "" or not string.find(header, COOKIE_NAME, 1, true) then
        return
    end
    local kept, removed = {}, false
    for part in string.gmatch(header, "([^;]+)") do
        local equals = string.find(part, "=", 1, true)
        if equals ~= nil and trimmed(string.sub(part, 1, equals - 1)) == COOKIE_NAME then
            removed = true
        else
            local value = trimmed(part)
            if value ~= "" then kept[#kept + 1] = value end
        end
    end
    if not removed then
        return
    end
    local value = #kept > 0 and table.concat(kept, "; ") or nil
    -- lighty.r.req_header writes through to the request; the older lighty.request table is a read-only copy.
    local headers = lighty.r and lighty.r.req_header
    if headers ~= nil and pcall(function() headers["Cookie"] = value end) and (headers["Cookie"] or "") == (value or "") then
        return
    end
    -- This lighttpd cannot rewrite the header: say so once per process (the status counters outlive requests).
    local first = pcall(function()
        local stats = lighty.status
        if stats == nil or (stats["pmss.panelCookieHeaderNotice"] or 0) ~= 0 then error("noted") end
        stats["pmss.panelCookieHeaderNotice"] = 1
    end)
    if first then print("pmss panelSession cookie header update unavailable") end
end

local function path_exists(path)
    local statter = lighty.stat or (lighty.c and lighty.c.stat)
    if statter then
        local ok, stat = pcall(statter, path)
        return ok and stat ~= nil
    end

    local file = io.open(path, "r")
    if file then
        file:close()
        return true
    end
    return false
end

-- Open the session record for update without ever creating it: "r+" fails when the record is missing. A record
-- that is signed out or replaced after this open stays unlinked from the path, so a write through this handle
-- lands on the inode that was read and validated, never on whatever the path names by then.
local function open_session(path)
    local file = io.open(path, "r+")
    if file then
        return file, true, nil
    end
    local err
    file, err = io.open(path, "r")
    return file, false, err
end

-- Read the record from the open handle. Also returns the byte offset of the ten seen digits when the record
-- holds exactly one seen line of exactly ten digits (the only field the gate ever rewrites), else nil.
local function read_session(file)
    local content = file:read(4097) or ""
    if #content > 4096 then
        return nil, nil, "oversize"
    end

    local session, seen_offset, seen_lines = {}, nil, 0
    local position = 1
    while position <= #content do
        local stop = content:find("[\r\n]", position) or (#content + 1)
        local key, value = content:sub(position, stop - 1):match("^([a-z]+)=([A-Za-z0-9]*)$")
        if key then
            session[key] = value
            if key == "seen" then
                seen_lines = seen_lines + 1
                seen_offset = value:match("^%d%d%d%d%d%d%d%d%d%d$") and (position - 1 + #"seen=") or nil
            end
        end
        position = stop + 1
    end
    if seen_lines ~= 1 then
        seen_offset = nil
    end
    return session, seen_offset, nil
end

-- Overwrite only the ten seen digits, in place, in one write: no truncation, no new file, no other field touched,
-- and the record keeps its owner and 0600 mode. A reader that lands inside those ten bytes can at worst see a mixed
-- number, which the lifetime checks reject (a later time than now) or read as an earlier one; the next request rewrites it.
local function refresh_seen(file, seen_offset, now)
    if now < 0 or now > 9999999999 then
        return false
    end
    if not file:seek("set", seen_offset) then
        return false
    end
    return file:write(string.format("%010d", now)) ~= nil and file:flush() ~= nil
end

local function session_valid(session, session_id, now)
    local created = tonumber(session["created"] or "")
    local seen = tonumber(session["seen"] or "")
    if not valid_hex(session["id"] or "", 64) or session["id"] ~= session_id then
        return false
    end
    if not created or not seen or now < created or now < seen then
        return false
    end
    return now - created <= ABSOLUTE_LIFETIME and now - seen <= IDLE_TIMEOUT
end

local function accepts_html()
    return string.find(string.lower(request_header("Accept")), "text/html", 1, true) ~= nil
end

local function escape_url(value)
    return (value:gsub("([^A-Za-z0-9._~/%-])", function(char)
        return string.format("%%%02X", string.byte(char))
    end))
end

-- Second run, from the physical-path hook: the first run (raw-url hook) already decided this request and left the
-- flag. Route conditions on the Cookie header are evaluated between the two hooks, so they still see the pair.
if req_env[STRIP_FLAG] == "1" then
    forward_without_session_cookie(request_header("Cookie"))
    return nil
end

local path = request_path()
local user = panel_user(path)
if not user then
    return nil
end

local prefix = "/user-" .. user
local relative = string.sub(path, #prefix + 1)
if relative == "/" .. LOGIN_SCRIPT or relative == "/" .. LOGOUT_SCRIPT then
    set_remote_user(user, "login")
    log_event(user, "login", "public-handler")
    return nil
end

local session_id = cookie_value(request_header("Cookie"), COOKIE_NAME)
-- The request goes on to whatever serves it; the second hook below takes the pair out once the config's own
-- conditions on the Cookie header have been evaluated.
req_env[STRIP_FLAG] = "1"
if valid_hex(session_id or "", 64) then
    local session_path = "/home/" .. user .. "/.lighttpd/" .. SESSION_FILE
    if path_exists(session_path) then
        local file, writable, open_err = open_session(session_path)
        if not file then
            log_event(user, "basic", "session-read-error-" .. (open_err or "open_failed"))
            return nil
        end
        local session, seen_offset, err = read_session(file)
        if session == nil then
            file:close()
            log_event(user, "basic", "session-read-error-" .. err)
            return nil
        end

        local now = os.time()
        if session_valid(session, session_id, now) then
            set_remote_user(user, "cookie")
            -- Every accepted request advances the idle clock, polling included; created is never touched, so the
            -- absolute cap holds. The clock moves at most once per SEEN_REFRESH_INTERVAL to keep fan-out cheap.
            local detail = "accepted"
            if now - tonumber(session["seen"]) >= SEEN_REFRESH_INTERVAL
                and not (writable and seen_offset and refresh_seen(file, seen_offset, now)) then
                detail = "seen-update-failed"
            end
            file:close()
            log_event(user, "cookie", detail)
            return nil
        end
        file:close()
    end
end

-- A dead session on a Bearer app must recover through the panel form, even with cached Basic credentials.
local app = relative:match("^/([^/]+)")
if app == "slskd" or app == "scryer" or app == "openclaw" then
    if request_header("Authorization"):sub(1, 7) == "Bearer " then
        lighty.header["WWW-Authenticate"] = "Bearer"
        log_event(user, "bearer", "session-required")
        return 401
    end
    local method = (lighty.env or {})["request.method"]
    if (method == "GET" or method == "HEAD") and accepts_html() then
        lighty.header["Location"] = prefix .. "/" .. LOGIN_SCRIPT .. "?return=" .. escape_url(path)
        log_event(user, "redirect", "login")
        return 302
    end
end

local authorization = request_header("Authorization")
if authorization ~= "" then
    log_event(user, "basic", "delegated")
    return nil
end

if accepts_html() then
    lighty.header["Location"] = prefix .. "/" .. LOGIN_SCRIPT .. "?return=" .. escape_url(path)
    log_event(user, "redirect", "login")
    return 302
end

log_event(user, "basic", "required")
return nil

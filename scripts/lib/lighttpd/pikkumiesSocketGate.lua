-- Accept only the exact Pikkumies socket; all faults delegate to existing Basic auth.
-- No writes, redirects, response status or account password handling belongs here.
local function ids_equal(stored, presented)
    if #stored ~= 64 or #presented ~= 64 then return false end
    -- Compare every byte without secret-string equality or version-specific APIs.
    local differences = 0
    for index = 1, 64 do
        local delta = string.byte(stored, index) - string.byte(presented, index)
        differences = differences + delta * delta
    end
    return differences == 0
end

local function authenticate()
    local env = lighty.env or lighty.r.req_attr
    local path = env["uri.path"] or ""
    local user = path:match("^/user%-([a-z][a-z0-9]*)/pikkumies/ws$")
    if not user or #user > 8 then return nil end
    local request = lighty.request or lighty.r.req_header
    local cookie = request["Cookie"] or request["cookie"] or ""
    local id, kept = nil, {}
    for part in cookie:gmatch("[^;]+") do
        local key, value = part:match("^%s*([^=]+)=(.-)%s*$")
        if key == "pmss_pikkumies_socket" then
            -- Duplicate cookie names are ambiguous; never accept either value.
            if id ~= nil then id = false else id = value end
        else
            kept[#kept + 1] = part:match("^%s*(.-)%s*$")
        end
    end
    -- Strip our credential even when it is invalid. The UI has its own token.
    request["Cookie"] = #kept > 0 and table.concat(kept, "; ") or nil
    if type(id) ~= "string" or #id ~= 64 or not id:match("^[0-9a-f]+$") then return nil end
    local file = io.open("/home/" .. user .. "/.lighttpd/pikkumies-socket", "rb")
    if not file then return nil end
    local ok, content = pcall(file.read, file, 1025)
    file:close()
    if not ok or not content or #content > 1024 then return nil end
    local now = os.time()
    for line in content:gmatch("[^\n]+") do
        local stored, created = line:match("^([0-9a-f]+)=(%d+)$")
        created = tonumber(created)
        if stored and #stored == 64 and created and now >= created and now - created < 28800
            and ids_equal(stored, id) then return user end
    end
    return nil
end

-- Catch our own errors: an uncaught magnet error would answer 500 even for valid Basic.
local ok, user = pcall(authenticate)
if ok and user then
    local env = lighty.req_env or (lighty.r and lighty.r.req_env)
    -- Keep even the external-auth handoff inside the fault boundary.
    pcall(function() env["REMOTE_USER"] = user end)
end
return nil

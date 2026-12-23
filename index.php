<?php

/**
 * Author: Somik Khan
 * @copyright 2025
 * Permissions: Editing or non-commercial usage is allowed.
 * Redistribution: Allowed with proper attribution.
 * Prohibition: Sale or commercial usage.
 * This script is provided as-is, without any warranty.
 * Use at your own risk.
 */

set_time_limit(300);
header('X-Accel-Buffering: no');
ob_implicit_flush(1);


class ip2country
{
    // Bump when the table layout changes, so that older databases get rebuilt on startup
    const SCHEMA_VERSION = 2;

    // Sources needed per IP version before a country is reported
    const MIN_SOURCES = 3;

    // A downloaded CSV with fewer rows than this is treated as broken
    const MIN_ROWS = 1000;

    // CSV lookups are slow, so only a few may run at the same time
    const MAX_CSV_LOOKUPS = 2;

    // Everything is stored under this folder
    var $db_dir = __DIR__ . "/db/";

    // Actual DB file
    var $db_file = __DIR__ . "/db/ip2country.sqlite";

    // CSV files go here
    var $ipv4_db = __DIR__ . "/db/ipv4/";
    var $ipv6_db = __DIR__ . "/db/ipv6/";

    // Downloads and the new database are prepared here before replacing the live files
    var $tmp_dir = __DIR__ . "/db/tmp/";

    // From: https://lite.ip2location.com and https://github.com/sapics/ip-location-db
    var $csv_links = array(
        "ipv4" => array(
            "https://download.ip2location.com/lite/IP2LOCATION-LITE-DB1.CSV.ZIP",
            "https://github.com/sapics/ip-location-db/releases/download/latest/user-country-ipv4-num.csv",
            "https://github.com/sapics/ip-location-db/releases/download/latest/iptoasn-country-ipv4-num.csv",
            "https://github.com/sapics/ip-location-db/releases/download/latest/server-country-ipv4-num.csv",
            "https://github.com/sapics/ip-location-db/releases/download/latest/dbip-country-ipv4-num.csv",
            "https://github.com/sapics/ip-location-db/releases/download/latest/geolite2-country-ipv4-num.csv",
        ),
        "ipv6" => array(
            "https://download.ip2location.com/lite/IP2LOCATION-LITE-DB1.IPV6.CSV.ZIP",
            "https://github.com/sapics/ip-location-db/releases/download/latest/user-country-ipv6-num.csv",
            "https://github.com/sapics/ip-location-db/releases/download/latest/iptoasn-country-ipv6-num.csv",
            "https://github.com/sapics/ip-location-db/releases/download/latest/server-country-ipv6-num.csv",
            "https://github.com/sapics/ip-location-db/releases/download/latest/dbip-country-ipv6-num.csv",
            "https://github.com/sapics/ip-location-db/releases/download/latest/geolite2-country-ipv6-num.csv",
        ),
    );

    var $local_ip_ranges = array(
        "ipv4" => [
            ['10.0.0.0',     '10.255.255.255'],
            ['127.0.0.0',    '127.255.255.255'],
            ['169.254.0.0',  '169.254.255.255'],
            ['172.16.0.0',   '172.31.255.255'],
            ['192.168.0.0',  '192.168.255.255'],
        ],
        "ipv6" => [
            ['fc00::', 'fdff:ffff:ffff:ffff:ffff:ffff:ffff:ffff'],
            ['fe80::', 'febf:ffff:ffff:ffff:ffff:ffff:ffff:ffff'],
            ['::1',    '::1'],
        ]
    );

    function __construct()
    {
        // Ensure directories exist
        foreach (array($this->ipv4_db, $this->ipv6_db, $this->tmp_dir) as $dir) {
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir))
                throw new Exception("Cannot create {$dir}. Please ensure the 'db' directory is writable by php.");
        }
    }

    // True if the database exists and has the current table layout
    function is_ready()
    {
        if (!file_exists($this->db_file)) return false;
        try {
            $db = new SQLite3($this->db_file, SQLITE3_OPEN_READONLY);
            $version = $db->querySingle("PRAGMA user_version");
            $db->close();
            return $version === self::SCHEMA_VERSION;
        } catch (Exception $ex) {
            return false;
        }
    }

    // Returns a handle that holds the lock until it is closed, or false if it is taken
    function get_lock($name)
    {
        $handle = fopen($this->db_dir . $name . ".lock", "c");
        if (!$handle) throw new Exception("Cannot create lock file: {$name}");
        if (flock($handle, LOCK_EX | LOCK_NB)) return $handle;
        fclose($handle);
        return false;
    }

    // Downloads all CSVs and rebuilds the database. The caller must hold the "update" lock.
    // The live database is only replaced once the new one is complete.
    function update()
    {
        set_time_limit(0);
        ignore_user_abort(true);

        foreach (glob($this->tmp_dir . "*") as $file) {
            if (is_file($file)) unlink($file);
        }

        echo "Downloading ip to country CSV files...\n";
        $this->download_csv_common($this->csv_links['ipv4'], $this->ipv4_db);
        $this->download_csv_common($this->csv_links['ipv6'], $this->ipv6_db);
        $this->populate_db();

        echo "All done!\n";
    }

    // A source that fails to download keeps its previous CSV
    function download_csv_common($links, $db_dir)
    {
        foreach ($links as $i => $link) {
            $csv_file = $db_dir . ($i + 1) . ".csv";
            echo "Downloading: $link\n";
            try {
                rename($this->download_csv($link), $csv_file);
                echo " -- Done\n";
            } catch (Exception $ex) {
                echo " -- FAILED: " . $ex->getMessage() . "\n";
                if (file_exists($csv_file) && filesize($csv_file) > 0)
                    echo " -- Keeping the previous copy\n";
            }
        }
    }

    // Downloads one link and returns the path of the verified CSV
    function download_csv($link)
    {
        $file = $this->tmp_dir . basename($link);
        $context = stream_context_create(array("http" => array("timeout" => 60, "user_agent" => "ip2country")));
        if (!@copy($link, $file, $context))
            throw new Exception(error_get_last()['message'] ?? "Download failed");

        // PHP does not report a connection that drops halfway, so check the size
        $expected = null;
        foreach (http_get_last_response_headers() ?? array() as $header) {
            if (stripos($header, "HTTP/") === 0) $expected = null; // next response after a redirect
            elseif (stripos($header, "Content-Length:") === 0) $expected = (int) trim(substr($header, 15));
        }
        clearstatcache();
        if ($expected !== null && filesize($file) !== $expected)
            throw new Exception("Incomplete download: got " . filesize($file) . " of {$expected} bytes");

        if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) === "zip") {
            $csv_name = basename($link, ".ZIP");
            $zip = new ZipArchive;
            if ($zip->open($file) !== true) throw new Exception("Not a valid zip file");
            $extracted = $zip->extractTo($this->tmp_dir, $csv_name);
            $zip->close();
            unlink($file);
            if (!$extracted) throw new Exception("{$csv_name} not found in the zip file");
            $file = $this->tmp_dir . $csv_name;
        }

        $rows = 0;
        foreach ($this->read_ranges($file) as $range) {
            if (++$rows >= self::MIN_ROWS) return $file;
        }
        throw new Exception("Only {$rows} valid rows found");
    }

    function populate_db()
    {
        $new_file = $this->tmp_dir . "new.sqlite";
        $db = new SQLite3($new_file, SQLITE3_OPEN_CREATE | SQLITE3_OPEN_READWRITE);
        $db->enableExceptions(true);

        foreach (array("ipv4" => $this->ipv4_db, "ipv6" => $this->ipv6_db) as $prefix => $dir) {
            $sources = 0;
            foreach (glob("{$dir}*.csv") as $file) {
                echo "Processing file: {$prefix}/" . basename($file) . "\n";
                $rows = $this->save_to_db($db, $file, $prefix);
                if ($rows >= self::MIN_ROWS) $sources++;
                echo " -- {$rows} rows\n";
            }
            if ($sources < self::MIN_SOURCES)
                throw new Exception("Only {$sources} usable {$prefix} sources, need " . self::MIN_SOURCES . ". The existing database was not changed.");
        }

        $db->exec("PRAGMA user_version = " . self::SCHEMA_VERSION);
        $db->close();

        // Requests that are still reading the old file are not affected
        if (!rename($new_file, $this->db_file))
            throw new Exception("Cannot replace the database file");
    }

    function save_to_db($db, $csv_file, $prefix)
    {
        $is_ipv6 = $prefix === "ipv6";
        $db_table = "{$prefix}_" . (int) basename($csv_file, ".csv");

        // IPv4 is stored as integers and IPv6 as 16 byte values, so both sort in numeric order
        $column = $is_ipv6 ? "BLOB" : "INTEGER";
        $type = $is_ipv6 ? SQLITE3_BLOB : SQLITE3_INTEGER;

        $db->exec("BEGIN");
        $db->exec("CREATE TABLE {$db_table} (
            start {$column} NOT NULL PRIMARY KEY,
            end {$column} NOT NULL,
            country TEXT NOT NULL
        ) WITHOUT ROWID");
        $stmt = $db->prepare("INSERT OR REPLACE INTO {$db_table} (start, end, country) VALUES (:start, :end, :country)");

        $rows = 0;
        foreach ($this->read_ranges($csv_file) as $range) {
            $stmt->bindValue(':start', $is_ipv6 ? $this->dec_to_bin($range[0]) : (int) $range[0], $type);
            $stmt->bindValue(':end', $is_ipv6 ? $this->dec_to_bin($range[1]) : (int) $range[1], $type);
            $stmt->bindValue(':country', $range[2], SQLITE3_TEXT);
            $stmt->execute();
            $rows++;
        }
        $stmt->close();
        $db->exec("COMMIT");
        return $rows;
    }

    // Decimal IPv6 address to the same 16 bytes that inet_pton() returns
    function dec_to_bin($dec)
    {
        return str_pad(gmp_export(gmp_init($dec, 10)), 16, "\0", STR_PAD_LEFT);
    }

    // Yields [start, end, country] for every valid line
    function read_ranges($path)
    {
        $file = fopen($path, 'r');
        if (!$file) throw new Exception("Could not open {$path}");

        while (($line = fgets($file)) !== false) {
            $parts = explode(",", str_replace('"', '', trim($line)));
            if (count($parts) >= 3 && ctype_digit($parts[0]) && ctype_digit($parts[1]))
                yield $parts;
        }
        fclose($file);
    }

    // True for IPv6, false for IPv4 and null if it is neither
    function is_ipv6($ip)
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))
            return false;
        else if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6))
            return true;
        else
            return null;
    }

    function is_local_ip($ip_raw, $is_ipv6)
    {
        $ip = inet_pton($ip_raw);
        foreach ($this->local_ip_ranges[$is_ipv6 ? "ipv6" : "ipv4"] as $range) {
            if (strcmp($ip, inet_pton($range[0])) >= 0 && strcmp($ip, inet_pton($range[1])) <= 0)
                return true;
        }
        return false;
    }

    // Expects a valid IP address
    function get_country($ip_raw, $from_csv = false)
    {
        $is_ipv6 = $this->is_ipv6($ip_raw);

        if ($this->is_local_ip($ip_raw, $is_ipv6)) {
            return array(
                "ip" => $ip_raw,
                "dec" => "Local IP",
                "country" => "Local",
                "confidence" => "100%",
                "raw_country" => array("Local"),
                "time_taken" => "0 ms",
            );
        }

        $req_start = microtime(true);
        $dec = $is_ipv6 ? gmp_strval(gmp_import(inet_pton($ip_raw))) : ip2long($ip_raw);

        $country_list = $from_csv
            ? $this->get_country_csv($dec, $is_ipv6)
            : $this->get_country_db($ip_raw, $is_ipv6);
        $reply = $this->calculate_confidence($country_list);

        return array(
            "ip" => $ip_raw,
            "dec" => $dec,
            "country" => $reply['country'],
            "confidence" => $reply['confidence'],
            "raw_country" => $country_list,
            "time_taken" => round((microtime(true) - $req_start) * 1000, 2) . " ms",
        );
    }

    function get_country_db($ip_raw, $is_ipv6)
    {
        $prefix = $is_ipv6 ? "ipv6" : "ipv4";
        $ip = $is_ipv6 ? inet_pton($ip_raw) : ip2long($ip_raw);

        $db = new SQLite3($this->db_file, SQLITE3_OPEN_READONLY);
        $db->enableExceptions(true);
        $db->busyTimeout(5000);

        $db_tables = array();
        $result = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name LIKE '{$prefix}_%' ORDER BY name");
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $db_tables[] = $row['name'];
        }

        $country_list = array();
        foreach ($db_tables as $db_table) {
            // Ranges do not overlap, so only the closest one below the IP can contain it
            $stmt = $db->prepare("SELECT end, country FROM {$db_table} WHERE start <= :ip ORDER BY start DESC LIMIT 1");
            $stmt->bindValue(':ip', $ip, $is_ipv6 ? SQLITE3_BLOB : SQLITE3_INTEGER);
            $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
            if ($row && ($is_ipv6 ? strcmp($ip, $row['end']) <= 0 : $ip <= $row['end']))
                $country_list[] = $row['country'];
        }
        return $country_list;
    }

    function get_country_csv($dec, $is_ipv6)
    {
        // IPv6 numbers are too big for PHP, so compare them as zero padded text
        $width = $is_ipv6 ? 39 : 10;
        $ip = str_pad((string) $dec, $width, "0", STR_PAD_LEFT);

        $country_list = array();
        foreach (glob(($is_ipv6 ? $this->ipv6_db : $this->ipv4_db) . "*.csv") as $file) {
            foreach ($this->read_ranges($file) as $range) {
                if (
                    strcmp($ip, str_pad($range[1], $width, "0", STR_PAD_LEFT)) <= 0
                    && strcmp($ip, str_pad($range[0], $width, "0", STR_PAD_LEFT)) >= 0
                ) {
                    $country_list[] = $range[2];
                    break;
                }
            }
        }
        return $country_list;
    }

    function calculate_confidence($country_list)
    {
        $confidence = 0;
        $mostCommonCountry = "Unknown";

        if (count($country_list) >= self::MIN_SOURCES) {
            $counts = array_count_values($country_list);

            // Get most common country and total items
            $mostCommonCountry = array_keys($counts, max($counts))[0];
            $total = count($country_list);
            $confidence = ($counts[$mostCommonCountry] / $total) * 100;
        }

        return array(
            "country" => $mostCommonCountry,
            "confidence" => round($confidence, 2) . "%"
        );
    }
}

// Command line usage: php index.php setup|update
if (PHP_SAPI === "cli") {
    exit(run_cli($argv[1] ?? ""));
}

$mode = request_param('mode');
if ($mode !== "") {
    try {
        handle_api($mode);
    } catch (Throwable $ex) {
        error_log($ex);
        send_json(array("error" => "Internal error. See the server log for details."), 500);
    }
    die();
}

function run_cli($mode)
{
    if ($mode !== "setup" && $mode !== "update") {
        echo "Usage: php index.php setup|update\n";
        return 2;
    }
    try {
        $ip2c = new ip2country;
        if ($mode === "setup" && $ip2c->is_ready()) {
            echo "Database is ready.\n";
            return 0;
        }
        $lock = $ip2c->get_lock("update");
        if (!$lock) {
            echo "An update is already running.\n";
            return 1;
        }
        $ip2c->update();
        return 0;
    } catch (Throwable $ex) {
        echo "Update failed: " . $ex->getMessage() . "\n";
        return 1;
    }
}

function handle_api($mode)
{
    if ($mode === "ip") {
        send_json(array("status" => "success", "ip" => get_remote_ip()));
        return;
    }

    $ip2c = new ip2country;
    if ($mode === "setup" || $mode === "update") {
        header("Content-Type: text/plain; charset=utf-8");
        if ($mode === "setup" && $ip2c->is_ready()) {
            echo "Database is ready. You can now search IPs.";
            return;
        }
        if (!is_update_allowed()) {
            http_response_code(403);
            echo "Not allowed. Send the server's UPDATE_TOKEN in the X-Update-Token header.";
            return;
        }
        $lock = $ip2c->get_lock("update");
        if (!$lock) {
            http_response_code(409);
            echo "An update is already running.";
            return;
        }
        try {
            $ip2c->update();
            echo "Database updated successfully.";
        } catch (Throwable $ex) {
            // Progress was already sent, so the status code cannot be changed anymore
            error_log($ex);
            echo "Update failed. See the server log for details.";
        }
    } elseif (in_array($mode, array("v1", "v2", "b64"), true)) {
        $ip = request_param('ip');
        if ($mode === "b64") $ip = (string) base64_decode($ip, true);

        if ($ip2c->is_ipv6($ip) === null) {
            log_lookup($mode, $ip, "refused=400");
            send_json(array("error" => "Not valid IPv4 or IPv6 address."), 400);
            return;
        }

        $from_csv = $mode === "v1";
        if ($from_csv) {
            $slot = false;
            for ($i = 1; $i <= ip2country::MAX_CSV_LOOKUPS && !$slot; $i++)
                $slot = $ip2c->get_lock("csv{$i}");
            if (!$slot) {
                log_lookup($mode, $ip, "refused=429");
                header("Retry-After: 5");
                send_json(array("error" => "Too many CSV lookups are running. Try again later or use /api/v2/."), 429);
                return;
            }
        } elseif (!$ip2c->is_ready()) {
            log_lookup($mode, $ip, "refused=503");
            header("Retry-After: 60");
            send_json(array("error" => "The database is not ready yet. Try again later."), 503);
            return;
        }
        $result = $ip2c->get_country($ip, $from_csv);
        log_lookup($mode, $ip, "country={$result['country']} confidence={$result['confidence']} sources="
            . (implode(",", $result['raw_country']) ?: "-"));
        send_json($result);
    } else {
        send_json(array("error" => "Unknown API endpoint."), 404);
    }
}

function send_json($data, $status = 200)
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_PRETTY_PRINT);
}

// Returns a request parameter as text, or "" if it is missing or an array
function request_param($name)
{
    $value = $_REQUEST[$name] ?? "";
    return is_string($value) ? trim($value) : "";
}

// start.sh writes UPDATE_TOKEN to this file. Without it, updates over HTTP are disabled.
function is_update_allowed()
{
    $token = trim((string) @file_get_contents("/run/ip2country/update_token"));
    return $token !== "" && hash_equals($token, $_SERVER['HTTP_X_UPDATE_TOKEN'] ?? "");
}

// Writes one line per lookup to the container console, unless LOG_LOOKUPS is false (set by start.sh)
function log_lookup($mode, $ip, $result)
{
    if (getenv("LOG_LOOKUPS") === "false") return;
    // The IP comes from the caller, so keep only characters an IP can have
    $ip = preg_replace('/[^0-9A-Fa-f:.]/', '?', substr($ip, 0, 45));
    $line = date("Y-m-d H:i:s") . " lookup client=" . get_remote_ip() . " ip=" . ($ip !== "" ? $ip : "-")
        . " api={$mode} {$result}\n";
    file_put_contents("php://stderr", $line);
}

// nginx already replaced this with the real client IP if the request came from a trusted proxy
function get_remote_ip()
{
    return $_SERVER['REMOTE_ADDR'] ?? 'UNKNOWN';
}

?>

<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>IP2Country Finder</title>

    <link rel="apple-touch-icon" sizes="180x180" href="./ico/apple-touch-icon.png">
    <link rel="icon" type="image/png" sizes="32x32" href="./ico/favicon-32x32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="./ico/favicon-16x16.png">
    <link rel="manifest" href="./ico/site.webmanifest">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-LN+7fdVzj6u52u30Kp6M/trliBMCMKTyK833zpbD+pXdCLuTusPj697FH4R/5mcr" crossorigin="anonymous">
    <script>
        function show_output(text) {
            document.getElementById("raw_data_div").style.display = "";
            document.getElementById("raw_data").textContent = text;
        }

        function post_data(endpoint = "./api/v2/") {
            const ip = document.getElementById("ip").value.trim();
            if (!ip) return false;

            show_output("Loading...");

            const http = new XMLHttpRequest();
            http.open("GET", endpoint + encodeURIComponent(ip), true);
            http.onload = function() {
                const is_json = (http.getResponseHeader("Content-Type") || "").startsWith("application/json");
                if (!is_json && endpoint.startsWith("./api/")) {
                    // The rewrite rule for /api/ did not match, so call the script directly
                    post_data("?mode=v2&ip=");
                } else {
                    show_output(http.responseText);
                }
            };
            http.onerror = function() {
                show_output("Request failed. Please try again.");
            };
            http.send();
            return false;
        }

        function update_db() {
            const token = prompt("Enter the update token (UPDATE_TOKEN):");
            if (!token) return false;

            const rawDataElem = document.getElementById("raw_data");
            show_output("Updating database...");

            const http = new XMLHttpRequest();
            http.open("GET", "./api/update", true);
            http.setRequestHeader("X-Update-Token", token);
            http.onprogress = http.onload = function() {
                show_output(http.responseText);
                rawDataElem.scrollTop = rawDataElem.scrollHeight;
            };
            http.onerror = function() {
                show_output("Connection lost. The update may still be running.");
            };
            http.send();
            return false;
        }
    </script>
</head>

<body data-bs-theme="dark">
    <div class="container-sm mt-3">
        <h3><a href="./">IP2Country Finder</a></h3>
        <form method="POST" action="./">
            Search IP:
            <div class="input-group mb-3">
                <input type="text" name="ip" id="ip" class="form-control" placeholder="IP address"
                    aria-label="IPv4 or IPv6 address" aria-describedby="button-addon2"
                    value="<?= htmlspecialchars(request_param('ip') ?: get_remote_ip(), ENT_QUOTES) ?>" />
                <button class="btn btn-outline-secondary" type="submit" onclick="return post_data();">Search</button>
            </div>
            <p class="fs-6"><a href="#" onclick="return update_db();">Update Database</a></p>
        </form>

        <div class="mb-3" id="raw_data_div" style="display: none;">
            <h4>API Response</h4>
            <pre id="raw_data" class="border p-3"></pre>
        </div>
        <div class="border p-3">
            <h4>How to use</h4>
            <p>To search an IP address, enter it in the input box above and click "Search". The response will be shown below.</p>
            <p>To update the database, click on the "Update Database" link. This will download the latest IP to country mappings. You need the update token that was set on the server.</p>
            <p>For API usage, you can access:</p>
            <ul>
                <li><code>/api/v1/{ip}</code> - Polls raw CSV files and returns JSON with country info (slow, only a few requests at a time)</li>
                <li><code>/api/v2/{ip}</code> - Polls sqlite database and returns JSON with country info</li>
                <li><code>/api/b64/{base64_encoded_ip}</code> - Polls sqlite database and returns JSON with country info for base64 encoded IP</li>
                <li><code>/api/ip</code> - Returns the remote IP address of the client</li>
                <li><code>/api/setup</code> - Shows if the database is ready. If it is not, sets it up (needs the <code>X-Update-Token</code> header)</li>
                <li><code>/api/update</code> - Updates the database with the latest IP to country mappings (needs the <code>X-Update-Token</code> header)</li>
            </ul>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/js/bootstrap.bundle.min.js" integrity="sha384-ndDqU0Gzau9qJ1lfW4pNLlhNTkCfHzAVBReH9diLvGRem5+R9g2FzA8ZGN954O5Q" crossorigin="anonymous"></script>
</body>

</html>

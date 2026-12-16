<?php

namespace Adminer;

add_driver("pg_remote_db", "RemoteDb");

if (isset($_GET["pg_remote_db"])) {
    define("Adminer\DRIVER", "pg_remote_db");

    class Db extends SqlDb {
        var $extension = "DB REST API";
        var int $timeout = 0;

        private string $apiUrl = "";
        private string $apiToken = "";
        private string $currentDb = "";
        private string $currentSchema = "";
        private string $username = "";

        function attach(array $server, $username, $password): string {
            $url = ($server["scheme"] ?: "https") . "://" . $server["host"]
                . ($server["port"] ? ":" . $server["port"] : "")
                . ($server["path"] ?? "");
            return $this->connectUrl($url, (string)$username, (string)$password);
        }

        function connectUrl(string $server, string $username, string $password): string {
            $server = trim($server);
            if ($server === "") {
                return 'Invalid server.';
            }

            $url = rtrim($server, '/');
            if (!preg_match('~^https?://~i', $url)) {
                $url = 'https://' . $url;
            }

            $parts = parse_url($url);
            if (!$parts || empty($parts['host']) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
                return 'Invalid server.';
            }
            if (isset($parts['port']) && ($parts['port'] > 65535 || ($parts['port'] < 1024 && !in_array($parts['port'], [80, 443], true)))) {
                return 'Connecting to privileged ports is not allowed.';
            }

            $this->apiUrl = $url;
            $this->apiToken = $password;
            $this->username = $username;
            $this->currentDb = (string)adminer()->database();

            $res = $this->sendRequest("SELECT version()");
            if (empty($res['success'])) {
                $this->error = (string)($res['error'] ?? 'Gagal terhubung ke API');
                return $this->error;
            }

            $versionRow = (string)($res['rows'][0][0] ?? $res['rows'][0]['version'] ?? '');
            $rawVersion = (string)($res['server_info'] ?? $versionRow);
            $this->flavor = (preg_match('~CockroachDB~', $versionRow) ? 'cockroach' : '');
            $this->server_info = preg_replace('~^\D*([\d.]+[-\w]*).*~', '\1', $rawVersion) ?: 'PostgreSQL via API';
            return '';
        }

        function set_charset(string $charset): bool {
            return (bool)$this->query("SET client_encoding TO " . $this->quote($charset));
        }

        function quote($string): string {
            return "'" . str_replace("'", "''", (string)$string) . "'";
        }

        function select_db($database): bool {
            $database = (string)$database;
            if ($this->currentDb !== $database) {
                $this->currentSchema = "";
            }
            $this->currentDb = $database;
            return true;
        }

        function select_schema(string $schema): void {
            $this->currentSchema = $schema;
        }

        function query($query, $unbuffered = false): Result|bool {
            return adminer()->executeQuery((string)$query, function () use ($query) {
                $res = $this->sendRequest((string)$query);
                $this->errno = 0;
                $this->error = "";

                if (empty($res['success'])) {
                    $this->errno = (int)($res['errno'] ?? 1);
                    $this->error = (string)($res['error'] ?? 'Unknown API Error');
                    $this->multi = false;
                    return false;
                }

                $this->affected_rows = (int)($res['affected_rows'] ?? 0);

                if (!empty($res['fields'])) {
                    $this->multi = new Result($res['rows'] ?? [], $res['fields']);
                    return $this->multi;
                }

                $this->multi = true;
                return true;
            });
        }

        function multi_query($query) {
            $this->multi = $this->query($query);
            return $this->multi;
        }

        function store_result() {
            return $this->multi;
        }

        function next_result(): bool {
            return false;
        }

        function result(string $query, int $field = 0): string|false|null {
            $result = $this->query($query);
            if (!$result instanceof Result) {
                return false;
            }
            $row = $result->fetch_row();
            return $row[$field] ?? false;
        }

        function warnings(): string {
            return '';
        }

        function close(): void {
        }

        private function sendRequest(string $sql): array {
            $payload = json_encode([
                'query' => $sql,
                'database' => $this->currentDb,
                'schema' => $this->currentSchema,
                'username' => $this->username,
                'password' => $this->apiToken,
            ], JSON_INVALID_UTF8_SUBSTITUTE);

            if ($payload === false) {
                return ['success' => false, 'error' => 'JSON encode error: ' . json_last_error_msg()];
            }

            $ch = curl_init($this->apiUrl);
            if ($ch === false) {
                return ['success' => false, 'error' => 'Failed to initialize cURL'];
            }

            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                ],
                CURLOPT_TIMEOUT => 30,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);
            }

            if ($response === false) {
                return ['success' => false, 'error' => 'cURL Error: ' . $curlErr];
            }

            $data = json_decode($response, true);
            if (!is_array($data)) {
                return ['success' => false, 'error' => "Invalid JSON response (HTTP $httpCode): " . substr($response, 0, 200)];
            }

            return $data;
        }
    }

    class Result {
        var int $num_rows = 0;
        private array $rows = [];
        private array $fields = [];
        private int $rowOffset = 0;
        private int $fieldOffset = 0;

        function __construct(array $rows, array $fields) {
            $this->rows = $rows;
            $this->fields = $fields;
            $this->num_rows = count($rows);
        }

        function fetch_row(): array|false {
            $row = $this->rows[$this->rowOffset++] ?? false;
            if (!is_array($row)) {
                return false;
            }
            return array_map([$this, 'normalize'], $row);
        }

        function fetch_assoc(): array|false {
            $row = $this->fetch_row();
            if($row !== false){
                $result = [];
                foreach($this->fields as $i => $field){
                    $result[$field['name']] = $row[$i] ?? null;
                }
                return $result;
            }
            return false;
        }

        private function normalize(mixed $value): mixed {
            if (is_bool($value)) {
                return $value ? "t" : "f";
            }
            return $value;
        }

        function fetch_field(): \stdClass|false {
            if (!isset($this->fields[$this->fieldOffset])) {
                return false;
            }
            $f = $this->fields[$this->fieldOffset++];
            return (object) [
                'name' => $f['name'] ?? '',
                'orgname' => $f['orgname'] ?? '',
                'table' => $f['table'] ?? '',
                'orgtable' => $f['orgtable'] ?? '',
                'native_type' => $f['type'] ?? '',
                'type' => 253,
                'length' => (int)($f['length'] ?? 0),
                'charsetnr' => 0,
            ];
        }

        function seek(int $offset): void {
            $this->rowOffset = max(0, $offset);
        }

        function __destruct() {
            $this->rows = [];
        }
    }

    class Driver extends SqlDriver {
        static $extensions = ["DB REST API"];
        static $jush = "pgsql";
        static $serverSchemes = ["http", "https"];
        static $serverPorts = [80, 443];
        static $serverPath = true;

        var $functions = ["char_length", "lower", "round", "to_hex", "to_timestamp", "upper"];
        var $grouping = ["avg", "count", "count distinct", "max", "min", "sum"];
        var $nsOid = "(SELECT oid FROM pg_namespace WHERE nspname = current_schema())";
        private array $userTypes = [];

        static function connect($server, $username, $password) {
            $connection = new Db;
            $error = $connection->connectUrl((string)$server, (string)$username, (string)$password);
            if ($error !== '') {
                return $error;
            }
            if ($connection->flavor === 'cockroach') {
                add_driver(DRIVER, "CockroachDB");
            }
            return $connection;
        }

        function __construct(Db $connection) {
            parent::__construct($connection);
            $this->types = [
                'Numbers' => ["smallint" => 5, "integer" => 10, "bigint" => 19, "boolean" => 1, "numeric" => 0, "real" => 7, "double precision" => 16, "money" => 20],
                'Date and time' => ["date" => 10, "time" => 8, "timestamp" => 19, "timestamptz" => 25, "interval" => 0],
                'Strings' => ["character" => 0, "character varying" => 0, "text" => 0, "tsquery" => 0, "tsvector" => 0, "uuid" => 0, "xml" => 0],
                'Binary' => ["bit" => 0, "bit varying" => 0, "bytea" => 0],
                'Network' => ["cidr" => 43, "inet" => 43, "macaddr" => 17, "macaddr8" => 23, "txid_snapshot" => 0],
                'Geometry' => ["box" => 0, "circle" => 0, "line" => 0, "lseg" => 0, "path" => 0, "point" => 0, "polygon" => 0],
            ];
            if (min_version(9.2, 0, $connection)) {
                $this->types['Strings']["json"] = 4294967295;
                $this->types['Ranges'] = ["int4range" => 0, "int8range" => 0, "numrange" => 0, "daterange" => 0, "tsrange" => 0, "tstzrange" => 0];
                if (min_version(9.4, 0, $connection)) {
                    $this->types['Strings']["jsonb"] = 4294967295;
                }
            }
            $this->insertFunctions = ["char" => "md5", "date|time" => "now"];
            $this->editFunctions = [number_type() => "+/-", "date|time" => "+ interval/- interval", "char|text" => "||"];
            if (min_version(12, 0, $connection)) {
                $this->generated[] = "STORED";
                if (min_version(18, 0, $connection)) {
                    $this->generated[] = "VIRTUAL";
                }
            }
            $this->partitionBy = ["RANGE", "LIST"];
            if (!$connection->flavor) {
                $this->partitionBy[] = "HASH";
            }
        }

        function operators($tableStatus): array {
            return ["=", "<", ">", "<=", ">=", "!=", "~", "~*", "!~", "LIKE", "LIKE %%", "ILIKE", "ILIKE %%", "IN", "BETWEEN", "IS NULL", "NOT LIKE", "NOT ILIKE", "NOT IN", "IS NOT NULL", "SQL"];
        }

        function enumLength(array $field): string {
            $oid = $this->userTypes[$field["type"]] ?? null;
            return ($oid && !preg_match('~]$~', $field["length"]) ? type_values($oid) : "");
        }

        function setUserTypes(array $userTypes): void {
            $this->userTypes = array_flip($userTypes);
            $this->types['User types'] = array_fill_keys(array_keys($this->userTypes), 0);
        }

        function insertReturning($table): string {
            $autoIncrement = array_filter(fields($table), function ($field) {
                return $field['auto_increment'];
            });
            return (count($autoIncrement) == 1 ? " RETURNING " . idf_escape(key($autoIncrement)) : "");
        }

        function insertUpdate($table, array $rows, array $primary): bool {
            $columns = array_keys(reset($rows));
            $conflict = [];
            $update = [];
            foreach ($columns as $key) {
                if (isset($primary[idf_unescape($key)])) {
                    $conflict[] = $key;
                } else {
                    $update[] = "$key = EXCLUDED.$key";
                }
            }
            if (!$conflict || !min_version(9.5) || count($conflict) != count($primary)) {
                return parent::insertUpdate($table, $rows, $primary);
            }
            $prefix = "INSERT INTO " . table($table) . " (" . implode(", ", $columns) . ") VALUES\n";
            $suffix = "\nON CONFLICT (" . implode(", ", $conflict) . ")" . ($update ? " DO UPDATE SET " . implode(", ", $update) : " DO NOTHING");
            $values = [];
            $length = 0;
            foreach ($rows as $set) {
                $value = "(" . implode(", ", $set) . ")";
                if ($values && strlen($prefix) + $length + strlen($value) + strlen($suffix) > 1e6) {
                    if (!queries($prefix . implode(",\n", $values) . $suffix)) {
                        return false;
                    }
                    $values = [];
                    $length = 0;
                }
                $values[] = $value;
                $length += strlen($value) + 2;
            }
            return queries($prefix . implode(",\n", $values) . $suffix);
        }

        function slowQuery($query, $timeout) {
            $this->conn->query("SET statement_timeout = " . (1000 * $timeout));
            $this->conn->timeout = 1000 * $timeout;
            return $query;
        }

        function convertSearch($idf, array $val, array $field): string {
            $like = preg_match('(LIKE|^!?~)', $val["op"]);
            $isText = preg_match('~^(character( varying)?|text|citext|bpchar|name)$~', $field["type"])
                || (!$like && preg_match('~' . number_type() . '|^(date|time|timetz|timestamp|timestamptz|boolean|uuid|inet|cidr|macaddr8?)$~', $field["type"]));
            return ($isText && !preg_match('~\[]$~', $field["full_type"]) ? $idf : "CAST($idf AS text)");
        }

        function quoteBinary($s): string {
            return "decode('" . bin2hex($s) . "', 'hex')";
        }

        function md5($idf, array $field): ?string {
            if (is_blob($field) || preg_match('~' . text_type() . '~', $field["type"])) {
                return "MD5($idf)";
            }
            return null;
        }

        function warnings(): string {
            return $this->conn->warnings();
        }

        function errorLine($query): int {
            return (preg_match('~^LINE (\d+):~m', $this->conn->error, $match) ? (int)$match[1] : 0);
        }

        function tableHelp($name, $isView = false): ?string {
            $links = ["information_schema" => "infoschema", "pg_catalog" => ($isView ? "view" : "catalog")];
            $link = $links[$_GET["ns"]] ?? null;
            if ($link) {
                return "$link-" . str_replace("_", "-", $name) . ".html";
            }
            return null;
        }

        function inheritsFrom($table): array {
            return get_rows("SELECT relname AS table, nspname AS ns FROM pg_class JOIN pg_inherits ON inhparent = oid JOIN pg_namespace ON relnamespace = pg_namespace.oid WHERE inhrelid = " . $this->tableOid($table) . " ORDER BY 2, 1");
        }

        function inheritedTables($table): array {
            return get_rows("SELECT relname AS table, nspname AS ns FROM pg_inherits JOIN pg_class ON inhrelid = oid JOIN pg_namespace ON relnamespace = pg_namespace.oid WHERE inhparent = " . $this->tableOid($table) . " ORDER BY 2, 1");
        }

        function partitionsInfo($table): array {
            $row = null;
            if (min_version(10)) {
                $res = $this->conn->query("SELECT * FROM pg_partitioned_table WHERE partrelid = " . $this->tableOid($table));
                $row = ($res instanceof Result ? $res->fetch_assoc() : null);
            }
            if ($row) {
                $cols = get_vals("SELECT attname FROM pg_attribute WHERE attrelid = $row[partrelid] AND attnum IN (" . str_replace(" ", ", ", $row["partattrs"]) . ")");
                $strategies = ['h' => 'HASH', 'l' => 'LIST', 'r' => 'RANGE'];
                return ["partition_by" => $strategies[$row["partstrat"]] ?? '', "partition" => implode(", ", array_map('Adminer\idf_escape', $cols))];
            }
            return [];
        }

        function routineTriggers($name): array {
            return get_rows("SELECT nspname AS ns, relname AS table, tgname AS trigger
FROM pg_trigger
JOIN pg_class ON tgrelid = pg_class.oid
JOIN pg_namespace ON relnamespace = pg_namespace.oid
WHERE NOT tgisinternal AND tgfoid = substring(" . q($name) . ", '[0-9]+\$')::oid
ORDER BY 1, 2, 3");
        }

        function tableOid($table): string {
            return "(SELECT oid FROM pg_class WHERE relnamespace = $this->nsOid AND relname = " . q($table) . " AND relkind IN ('r', 'm', 'v', 'f', 'p'))";
        }

        function allFields(): array {
            $return = [];
            $rows = get_rows("SELECT c.relname AS tab, a.attname AS field, a.attnotnull::int,
	format_type(a.atttypid, a.atttypmod) AS full_type, i.indrelid AS primary
FROM pg_class c
JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped
LEFT JOIN pg_index i ON i.indrelid = c.oid AND i.indisprimary AND a.attnum = ANY(i.indkey)
WHERE c.relnamespace = $this->nsOid
AND c.relkind IN ('r', 'm', 'v', 'f', 'p')" . (min_version(10) ? "
AND c.relispartition IS NOT TRUE" : "") . "
ORDER BY c.relname, a.attnum", $this->conn);
            foreach ($rows as $row) {
                parse_full_type($row);
                $row["null"] = !$row["attnotnull"];
                $return[$row["tab"]][] = $row;
            }
            return $return;
        }

        function indexAlgorithms(array $tableStatus): array {
            static $return = [];
            if (!$return) {
                $return = get_vals("SELECT amname FROM pg_am" . (min_version(9.6) ? " WHERE amtype = 'i'" : "") . " ORDER BY amname = '" . ($this->conn->flavor == 'cockroach' ? "prefix" : "btree") . "' DESC, amname");
            }
            return $return;
        }

        function indexOpclasses(): array {
            static $return = [];
            if (!$return && $this->conn->flavor != 'cockroach') {
                $return = get_vals("SELECT DISTINCT opcname FROM pg_catalog.pg_opclass WHERE NOT opcdefault ORDER BY opcname");
            }
            return $return;
        }

        function supportsIndex(array $tableStatus): bool {
            return ($tableStatus["Engine"] ?? '') != "view";
        }

        function hasCStyleEscapes(): bool {
            static $cStyle;
            if ($cStyle === null) {
                $cStyle = (get_val("SHOW standard_conforming_strings", 0, $this->conn) == "off");
            }
            return $cStyle;
        }

        function hasEstimatedRows(): bool {
            return true;
        }

        function isSystem($db, $ns = ""): bool {
            return ($ns != ""
                ? information_schema($db, $ns) || preg_match('~^pg_~', $ns)
                : in_array($db, ["postgres", "template1"]) || ($this->conn->flavor == 'cockroach' && $db == "system"));
        }
    }

    // --- Fungsi Dialek PostgreSQL (Adminer 6.3.2 Signatures) ---

    function idf_escape(string $idf): string {
        return '"' . str_replace('"', '""', $idf) . '"';
    }

    function table(string $idf): string {
        return (($_POST["schema_style"] ?? null) === "" && ($_GET["ns"] ?? "") != "" ? idf_escape($_GET["ns"]) . "." : "") . idf_escape($idf);
    }

    function get_databases(bool $flush): array {
        return get_vals("SELECT datname FROM pg_database WHERE datallowconn = TRUE AND has_database_privilege(datname, 'CONNECT') ORDER BY datname");
    }

    function limit(string $query, string $where, ?int $limit, int $offset = 0, string $separator = " "): string {
        return " $query$where" . ($limit ? $separator . "LIMIT $limit" . ($offset ? " OFFSET $offset" : "") : "");
    }

    function limit1(string $table, string $query, string $where, string $separator = "\n"): string {
        return (preg_match('~^INTO~', $query)
            ? limit($query, $where, 1, 0, $separator)
            : " $query" . (is_view(table_status1($table)) ? $where : $separator . "WHERE (tableoid, ctid) = (SELECT tableoid, ctid FROM " . table($table) . $where . $separator . "LIMIT 1)"));
    }

    function db_collation(string $db, array $collations): string {
        static $return;
        if ($return === null) {
            $return = get_key_vals("SELECT datname, datcollate FROM pg_database");
        }
        return (string)($return[$db] ?? "");
    }

    function logged_user(): string {
        return (string)get_val("SELECT user");
    }

    function tables_list(): array {
        $query = "SELECT table_name, table_type FROM information_schema.tables WHERE table_schema = current_schema()";
        if (support("materializedview")) {
            $query .= "\nUNION ALL\nSELECT matviewname, 'MATERIALIZED VIEW' FROM pg_matviews WHERE schemaname = current_schema()";
        }
        $query .= "\nORDER BY 1";
        return get_key_vals($query);
    }

    function count_tables(array $databases): array {
        $return = [];
        foreach ($databases as $db) {
            if (connection()->select_db($db)) {
                $return[$db] = count(tables_list());
            }
        }
        return $return;
    }

    function table_status(string $name = "", bool $fast = false): array {
        static $pgTableSize;
        if ($pgTableSize === null) {
            $pgTableSize = get_val("SELECT 'pg_table_size'::regproc");
        }
        $sequences = (!$fast && min_version(10));
        $return = [];
        $rows = get_rows("SELECT
	relname AS \"Name\",
	CASE relkind WHEN 'v' THEN 'view' WHEN 'm' THEN 'materialized view' ELSE 'table' END AS \"Engine\"" . ($pgTableSize ? ",
	pg_table_size(c.oid) AS \"Data_length\",
	pg_indexes_size(c.oid) AS \"Index_length\"" : "") . ",
	obj_description(c.oid, 'pg_class') AS \"Comment\",
	" . (min_version(12) ? "''" : "CASE WHEN relhasoids THEN 'oid' ELSE '' END") . " AS \"Oid\",
	reltuples AS \"Rows\",
	EXISTS (SELECT 1 FROM pg_index WHERE indrelid = c.oid AND NOT indisvalid)::int AS invalid_index,
	" . ($sequences ? "seq.last_value" : "NULL") . " AS \"Auto_increment\"" . (min_version(10) ? ",
	relispartition::int AS dependent,
	CASE WHEN relispartition THEN (SELECT p.relname FROM pg_inherits JOIN pg_class p ON p.oid = inhparent WHERE inhrelid = c.oid) END AS partition_of" : "") . "
FROM pg_class c
" . ($sequences ? "LEFT JOIN (
	SELECT d.refobjid, max(s.last_value) AS last_value
	FROM pg_depend d
	JOIN pg_class sc ON sc.oid = d.objid AND sc.relkind = 'S' AND sc.relnamespace = " . driver()->nsOid . "
	JOIN pg_sequences s ON s.schemaname = current_schema() AND s.sequencename = sc.relname
	WHERE d.classid = 'pg_class'::regclass AND d.refclassid = 'pg_class'::regclass AND d.deptype IN ('a', 'i')
	" . ($name != "" ? "AND d.refobjid = " . driver()->tableOid($name) : "") . "
	GROUP BY d.refobjid
) seq ON seq.refobjid = c.oid
" : "") . "WHERE relkind IN ('r', 'm', 'v', 'f', 'p')
AND relnamespace = " . driver()->nsOid . "
" . ($name != "" ? "AND relname = " . q($name) : "ORDER BY relname"));
        foreach ($rows as $row) {
            $return[$row["Name"]] = $row;
        }
        return $return;
    }

    function is_view(array $table_status): bool {
        return in_array($table_status["Engine"] ?? '', ["view", "materialized view"]);
    }

    function fk_support(array $table_status): bool {
        return true;
    }

    function parse_full_type(array &$field): void {
        static $aliases = [
            'timestamp without time zone' => 'timestamp',
            'timestamp with time zone' => 'timestamptz',
            'time without time zone' => 'time',
            'time with time zone' => 'timetz',
        ];
        if (!preg_match('~([^([]+)(\((.*)\))?([a-z ]+)?((\[[0-9]*])*)$~', $field["full_type"], $match)) {
            $field["type"] = $field["full_type"];
            $field["length"] = "";
            return;
        }
        $type = $match[1] ?? '';
        $paren = $match[2] ?? '';
        $field["length"] = ($match[3] ?? '');
        $after = $match[4] ?? '';
        $array = $match[5] ?? '';
        $field["length"] .= $array;
        $fullName = $type . $after;
        if (isset($aliases[$fullName])) {
            $field["type"] = $aliases[$fullName];
            $field["full_type"] = $field["type"] . $paren . $array;
        } else {
            $unquoted = idf_unescape($type);
            $field["type"] = (is_user_type($unquoted) ? $unquoted : $type);
            $field["full_type"] = $field["type"] . $paren . $after . $array;
        }
    }

    function fields(string $table): array {
        $return = [];
        $rows = get_rows("SELECT
	a.attname AS field,
	format_type(a.atttypid, a.atttypmod) AS full_type,
	pg_get_expr(d.adbin, d.adrelid) AS default,
	a.attnotnull::int,
	i.indrelid AS primary,
	t.typcategory,
	col_description(a.attrelid, a.attnum) AS comment" . (min_version(10) ? ",
	a.attidentity" . (min_version(12) ? ",
	a.attgenerated" : "") : "") . "
FROM pg_attribute a
JOIN pg_type t ON t.oid = a.atttypid
LEFT JOIN pg_attrdef d ON a.attrelid = d.adrelid AND a.attnum = d.adnum
LEFT JOIN pg_index i ON a.attrelid = i.indrelid AND a.attnum = ANY(i.indkey) AND i.indisprimary
WHERE a.attrelid = " . driver()->tableOid($table) . "
AND NOT a.attisdropped
AND a.attnum > 0
ORDER BY a.attnum");
        foreach ($rows as $row) {
            parse_full_type($row);
            $row["default_sql"] = ($row["default"] !== null && !($row["attidentity"] ?? '') && !($row["attgenerated"] ?? '')
                && !preg_match("~^(('(?:[^']|'')*'|NULL)(::[^,)]+)?|[-+]?[\\d.]+|true|false)$~s", (string)$row["default"]));
            if (in_array($row['attidentity'] ?? '', ['a', 'd'])) {
                $row['default'] = 'GENERATED ' . ($row['attidentity'] == 'd' ? 'BY DEFAULT' : 'ALWAYS') . ' AS IDENTITY';
            }
            $row["generated"] = idx(["s" => "STORED", "v" => "VIRTUAL"], $row["attgenerated"] ?? '', "");
            $row["composite"] = ($row["typcategory"] == "C");
            $row["null"] = !$row["attnotnull"];
            $row["auto_increment"] = !empty($row['attidentity']) || preg_match('~^nextval\(~i', (string)$row["default"]) || preg_match('~^unique_rowid\(~', (string)$row["default"]);
            $row["privileges"] = ["insert" => 1, "select" => 1, "update" => 1, "where" => 1, "order" => 1];
            if (!$row['generated'] && preg_match('~(.+)::[^,)]+(.*)~', (string)$row["default"], $match) && ($match[2] != "" || preg_match("~^('.*'|NULL)\$~s", $match[1]))) {
                $row["default"] = ($match[1] == "NULL" ? null : idf_unescape($match[1]) . $match[2]);
            }
            $return[$row["field"]] = $row;
        }
        return $return;
    }

    function indexes(string $table, ?Db $connection2 = null): array {
        $conn = connection($connection2);
        $return = [];
        $tableOid = driver()->tableOid($table);
        $columns = get_key_vals("SELECT attnum, attname FROM pg_attribute WHERE attrelid = $tableOid AND attnum > 0", $conn);
        $rows = get_rows("SELECT relname, indisunique::int, indisprimary::int, indisvalid::int, indkey, indoption, amname,
	pg_get_expr(indpred, indrelid, true) AS partial, pg_get_expr(indexprs, indrelid) AS indexpr" . ($conn->flavor == 'cockroach' ? "" : ",
	(SELECT string_agg(CASE WHEN opcdefault THEN '' ELSE opcname END, ' ' ORDER BY s)
		FROM generate_subscripts(indclass, 1) AS s JOIN pg_catalog.pg_opclass ON pg_opclass.oid = indclass[s]) AS opclasses") . "
FROM pg_index
JOIN pg_class ON indexrelid = oid
JOIN pg_am ON pg_am.oid = pg_class.relam
WHERE indrelid = $tableOid
ORDER BY indisprimary DESC, indisunique DESC", $conn);
        foreach ($rows as $row) {
            $name = $row["relname"];
            $return[$name]["type"] = ($row["indisprimary"] ? "PRIMARY" : ($row["indisunique"] ? "UNIQUE" : "INDEX"));
            $return[$name]["columns"] = [];
            $return[$name]["descs"] = [];
            $return[$name]["algorithm"] = $row["amname"];
            $return[$name]["partial"] = $row["partial"];
            $return[$name]["invalid"] = !$row["indisvalid"];
            $exprs = preg_split('~(?<=\)), (?=\()~', (string)$row["indexpr"]);
            foreach (explode(" ", (string)$row["indkey"]) as $indkey) {
                $return[$name]["columns"][] = ($indkey ? ($columns[$indkey] ?? '') : array_shift($exprs));
            }
            foreach (explode(" ", (string)$row["indoption"]) as $indoption) {
                $return[$name]["descs"][] = (intval($indoption) & 1 ? '1' : null);
            }
            $return[$name]["opclasses"] = (($row["opclasses"] ?? "") != "" ? explode(" ", $row["opclasses"]) : []);
            $return[$name]["lengths"] = [];
        }
        return $return;
    }

    function foreign_keys(string $table): array {
        $return = [];
        $rows = get_rows("SELECT conname, condeferrable::int AS deferrable, condeferred::int AS deferred, pg_get_constraintdef(oid) AS definition
FROM pg_constraint
WHERE conrelid = " . driver()->tableOid($table) . "
AND contype = 'f'::char
ORDER BY conkey, conname");
        foreach ($rows as $row) {
            $row['deferrable'] = ($row['deferrable'] ? '' : 'NOT ') . 'DEFERRABLE' . ($row['deferred'] ? ' INITIALLY DEFERRED' : '');
            if (preg_match('~FOREIGN KEY\s*\((.+)\)\s*REFERENCES (.+)\((.+)\)(.*)$~iA', (string)$row['definition'], $match)) {
                $row['source'] = array_map('Adminer\idf_unescape', array_map('trim', explode(',', $match[1])));
                if (preg_match('~^(("([^"]|"")+"|[^"]+)\.)?"?("([^"]|"")+"|[^"]+)$~', $match[2], $targetMatch)) {
                    $row['ns'] = idf_unescape($targetMatch[2]);
                    $row['table'] = idf_unescape($targetMatch[4]);
                }
                $row['target'] = array_map('Adminer\idf_unescape', array_map('trim', explode(',', $match[3])));
                $row['on_delete'] = (preg_match("~ON DELETE (" . driver()->onActions . ")~", $match[4], $actionMatch) ? $actionMatch[1] : 'NO ACTION');
                $row['on_update'] = (preg_match("~ON UPDATE (" . driver()->onActions . ")~", $match[4], $actionMatch) ? $actionMatch[1] : 'NO ACTION');
                $return[$row['conname']] = $row;
            }
        }
        return $return;
    }

    function view(string $name): array {
        return ["select" => trim((string)get_val("SELECT pg_get_viewdef(" . driver()->tableOid($name) . ")"))];
    }

    function collations(): array {
        return (isset($_GET["database"]) && DB == "" && connection()->flavor != 'cockroach' && min_version(13)
            ? get_vals("SELECT DISTINCT collcollate FROM pg_collation WHERE collprovider = 'c' ORDER BY 1")
            : []);
    }

    function information_schema(?string $db, string $ns = ""): bool {
        $system = ["information_schema", "pg_catalog", "pg_toast"];
        if (connection()->flavor == 'cockroach') {
            $system[] = "crdb_internal";
            $system[] = "pg_extension";
        }
        return in_array($ns != "" ? $ns : get_schema(), $system);
    }

    function error(): string {
        $error = h(connection()->error);
        if (preg_match('~^(.*\n)?([^\n]*)\n( *)\^(\n.*)?$~s', $error, $match)) {
            $error = $match[1] . preg_replace('~((?:[^&]|&[^;]*;){' . strlen($match[3]) . '})(.*)~', '\1<b>\2</b>', $match[2]) . $match[4];
        }
        return nl_br($error);
    }

    function create_database(string $db, string $collation): bool {
        return queries("CREATE DATABASE " . idf_escape($db) . ($collation ? " TEMPLATE template0 LOCALE " . q($collation) : ""));
    }

    function drop_databases(array $databases): bool {
        connection()->close();
        return apply_queries("DROP DATABASE", $databases, 'Adminer\idf_escape');
    }

    function rename_database(string $name, string $collation): bool {
        connection()->close();
        return (bool)queries("ALTER DATABASE " . idf_escape(DB) . " RENAME TO " . idf_escape($name));
    }

    function auto_increment(): string {
        return "";
    }

    function alter_table(string $table, string $name, array $fields, array $foreign, ?string $comment, string $engine, string $collation, string $auto_increment, array $partitioning): bool {
        $alter = [];
        $queries = [];
        if ($table != "" && $table != $name) {
            $queries[] = "ALTER TABLE " . table($table) . " RENAME TO " . table($name);
        }
        $sequence = "";
        $origFields = ($table != "" ? fields($table) : []);
        foreach ($fields as $field) {
            $column = idf_escape($field[0]);
            $val = $field[1];
            if (!$val) {
                $alter[] = "DROP $column";
            } else {
                $origField = $origFields[$field[0]] ?? null;
                $origProcessed = ($origField ? process_field($origField, $origField) : []);
                $colComment = $val[5];
                unset($val[5]);
                if ($field[0] == "") {
                    if (isset($val[6])) {
                        $val[1] = ($val[1] == " bigint" ? " big" : ($val[1] == " smallint" ? " small" : " ")) . "serial";
                    }
                    $alter[] = ($table != "" ? "ADD " : "  ") . implode($val);
                    if (isset($val[6])) {
                        $alter[] = ($table != "" ? "ADD" : " ") . " PRIMARY KEY ($val[0])";
                    }
                } else {
                    if ($column != $val[0]) {
                        $queries[] = "ALTER TABLE " . table($name) . " RENAME $column TO $val[0]";
                    }
                    if ($val[1] != ($origProcessed[1] ?? '')) {
                        $alter[] = "ALTER $column TYPE$val[1]";
                    }
                    if ($val[3] != ($origProcessed[3] ?? '') || isset($val[6]) != isset($origProcessed[6])) {
                        $seqName = $table . "_" . idf_unescape($val[0]) . "_seq";
                        $alter[] = "ALTER $column " . ($val[3]
                            ? "SET" . preg_replace('~GENERATED ALWAYS(.*) (STORED|VIRTUAL)~', 'EXPRESSION\1', $val[3])
                            : (isset($val[6]) ? "SET DEFAULT nextval(" . q($seqName) . ")" : "DROP DEFAULT"));
                        if (isset($val[6])) {
                            $sequence = "CREATE SEQUENCE IF NOT EXISTS " . idf_escape($seqName) . " OWNED BY " . idf_escape($table) . ".$val[0]";
                        }
                    }
                    if ($val[2] != ($origProcessed[2] ?? '')) {
                        $alter[] = "ALTER $column " . ($val[2] == " NULL" ? "DROP NOT" : "SET") . $val[2];
                    }
                }
                if ($colComment != ($origProcessed[5] ?? '')) {
                    $queries[] = "COMMENT ON COLUMN " . table($name) . ".$val[0] IS " . ($colComment != "" ? substr($colComment, 9) : "''");
                }
            }
        }
        if ($table == "") {
            $alter = array_merge($alter, $foreign);
            $partition = "";
            if ($partitioning) {
                $cockroach = (connection()->flavor == 'cockroach');
                $partition = " PARTITION BY $partitioning[partition_by]($partitioning[partition])";
                if ($partitioning["partition_by"] == 'HASH') {
                    $parts = (int)$partitioning["partitions"];
                    for ($i = 0; $i < $parts; $i++) {
                        $queries[] = "CREATE TABLE " . idf_escape($name . "_$i") . " PARTITION OF " . idf_escape($name) . " FOR VALUES WITH (MODULUS $parts, REMAINDER $i)";
                    }
                } else {
                    $minValue = "MINVALUE";
                    foreach ($partitioning["partition_names"] as $i => $key) {
                        $val = $partitioning["partition_values"][$i];
                        $range = " VALUES " . ($partitioning["partition_by"] == 'LIST' ? "IN ($val)" : "FROM ($minValue) TO ($val)");
                        if ($cockroach) {
                            $partition .= ($i ? "," : " (") . "\n  PARTITION " . (preg_match('~^DEFAULT$~i', $key) ? $key : idf_escape($key)) . "$range";
                        } else {
                            $queries[] = "CREATE TABLE " . idf_escape($name . "_$key") . " PARTITION OF " . idf_escape($name) . " FOR$range";
                        }
                        $minValue = $val;
                    }
                    $partition .= ($cockroach ? "\n)" : "");
                }
            }
            array_unshift($queries, "CREATE TABLE " . table($name) . " (\n" . implode(",\n", $alter) . "\n)$partition");
        } else {
            if ($alter) {
                array_unshift($queries, "ALTER TABLE " . table($table) . "\n" . implode(",\n", $alter));
            }
            if ($foreign) {
                $queries[] = "ALTER TABLE " . table($name) . "\n" . implode(",\n", $foreign);
            }
        }
        if ($sequence) {
            array_unshift($queries, $sequence);
        }
        if ($comment !== null) {
            $queries[] = "COMMENT ON TABLE " . table($name) . " IS " . q($comment);
        }
        foreach ($queries as $sql) {
            if (!queries($sql)) {
                return false;
            }
        }
        if ($auto_increment != "") {
            foreach (fields($name) as $col => $field) {
                if ($field["auto_increment"]) {
                    return (bool)queries("SELECT setval(pg_get_serial_sequence(" . q(table($name)) . ", " . q($col) . "), $auto_increment)");
                }
            }
        }
        return true;
    }

    function alter_indexes(string $table, array $alter): bool {
        $add = [];
        $drop = [];
        $queries = [];
        $concurrently = (support("concurrent_indexes") && !empty($_POST["concurrently"]) ? " CONCURRENTLY" : "");
        foreach ($alter as $val) {
            if ($val[0] == "UNIQUE" && $val[2] == "DROP" && !get_val("SELECT 1 FROM pg_constraint JOIN pg_class ON conindid = pg_class.oid WHERE conrelid = " . driver()->tableOid($table) . " AND relname = " . q($val[1]))) {
                $val[0] = "INDEX";
            }
            if ($val[0] != "INDEX") {
                $add[] = ($val[2] == "DROP"
                    ? "\nDROP CONSTRAINT " . idf_escape($val[1])
                    : "\nADD" . ($val[1] != "" ? " CONSTRAINT " . idf_escape($val[1]) : "") . " $val[0] " . ($val[0] == "PRIMARY" ? "KEY " : "") . "(" . implode(", ", $val[2]) . ")");
            } elseif ($val[2] == "DROP") {
                $drop[] = idf_escape($val[1]);
            } else {
                $queries[] = "CREATE INDEX$concurrently " . idf_escape($val[1] != "" ? $val[1] : uniqid($table . "_")) . " ON " . table($table) . ($val[3] ? " USING $val[3]" : "") . " (" . implode(", ", $val[2]) . ")" . ($val[4] ? " WHERE $val[4]" : "");
            }
        }
        if ($add) {
            array_unshift($queries, "ALTER TABLE " . table($table) . implode(",", $add));
        }
        if ($drop) {
            $queries = array_merge(($concurrently ? array_map(function ($idx) {
                return "DROP INDEX CONCURRENTLY $idx";
            }, $drop) : ["DROP INDEX " . implode(", ", $drop)]), $queries);
        }
        foreach ($queries as $sql) {
            if (!queries($sql)) {
                return false;
            }
        }
        return true;
    }

    function truncate_tables(array $tables): bool {
        return (bool)queries("TRUNCATE " . implode(", ", array_map('Adminer\table', $tables)));
    }

    function drop_kinds(array $tables): array {
        $kinds = ["MATERIALIZED VIEW" => [], "VIEW" => [], "TABLE" => []];
        foreach ($tables as $name => $status) {
            $kinds[strtoupper($status["Engine"] ?? 'TABLE')][] = table($name);
        }
        return array_filter($kinds);
    }

    function drop_views(array $views): bool {
        return drop_tables($views);
    }

    function drop_tables(array $tables): bool {
        $statuses = [];
        foreach ($tables as $table) {
            $statuses[$table] = table_status1($table);
        }
        foreach (drop_kinds($statuses) as $kind => $items) {
            if (!queries("DROP $kind " . implode(", ", $items))) {
                return false;
            }
        }
        return true;
    }

    function move_tables(array $tables, array $views, string $target): bool {
        foreach (array_merge($tables, $views) as $table) {
            $status = table_status1($table);
            if (!queries("ALTER " . strtoupper($status["Engine"] ?? 'TABLE') . " " . table($table) . " SET SCHEMA " . idf_escape($target))) {
                return false;
            }
        }
        return true;
    }

    function trigger(string $name, string $table): array {
        if ($name == "") {
            return ["Statement" => "EXECUTE PROCEDURE ()"];
        }
        $columns = [];
        $where = "WHERE trigger_schema = current_schema() AND event_object_table = " . q($table) . " AND trigger_name = " . q($name);
        foreach (get_rows("SELECT * FROM information_schema.triggered_update_columns $where") as $row) {
            $columns[] = $row["event_object_column"];
        }
        $return = [];
        foreach (get_rows('SELECT trigger_name AS "Trigger", action_timing AS "Timing", event_manipulation AS "Event", \'FOR EACH \' || action_orientation AS "Type", action_statement AS "Statement"
FROM information_schema.triggers' . "\n$where\nORDER BY event_manipulation DESC") as $row) {
            if ($columns && $row["Event"] == "UPDATE") {
                $row["Event"] .= " OF";
            }
            $row["Of"] = implode(", ", $columns);
            if ($return) {
                $row["Event"] .= " OR $return[Event]";
            }
            $return = $row;
        }
        return $return;
    }

    function triggers(string $table): array {
        $return = [];
        $functions = [];
        foreach (get_rows('SELECT t.tgname, r.routine_schema AS ns, r.specific_name AS function, r.routine_name AS name
FROM pg_catalog.pg_trigger t
JOIN information_schema.routines r ON substring(r.specific_name, \'[0-9]+$\')::oid = t.tgfoid
WHERE NOT t.tgisinternal AND t.tgrelid = (
	SELECT c.oid FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = current_schema() AND c.relname = ' . q($table) . '
)') as $row) {
            $functions[array_shift($row)] = $row;
        }
        foreach (get_rows("SELECT * FROM information_schema.triggers WHERE trigger_schema = current_schema() AND event_object_table = " . q($table)) as $row) {
            $trigger = trigger($row["trigger_name"], $table);
            $return[$trigger["Trigger"]] = [$trigger["Timing"], $trigger["Event"]];
            if (isset($functions[$trigger["Trigger"]])) {
                $return[$trigger["Trigger"]][] = $functions[$trigger["Trigger"]];
            }
        }
        return $return;
    }

    function trigger_options(): array {
        return [
            "Timing" => ["BEFORE", "AFTER"],
            "Event" => [
                "INSERT", "UPDATE", "UPDATE OF", "DELETE", "INSERT OR UPDATE", "INSERT OR UPDATE OF",
                "DELETE OR INSERT", "DELETE OR UPDATE", "DELETE OR UPDATE OF", "DELETE OR INSERT OR UPDATE", "DELETE OR INSERT OR UPDATE OF",
            ],
            "Type" => ["FOR EACH ROW", "FOR EACH STATEMENT"],
        ];
    }

    function routine(string $name, string $type): array {
        $options = routine_options($type);
        $select = array_intersect_key([
            "VOLATILITY" => "CASE p.provolatile WHEN 'i' THEN 'IMMUTABLE' WHEN 's' THEN 'STABLE' ELSE 'VOLATILE' END",
            "NULL_INPUT" => "CASE WHEN p.proisstrict THEN 'RETURNS NULL ON NULL INPUT' ELSE 'CALLED ON NULL INPUT' END",
            "SECURITY" => "CASE WHEN p.prosecdef THEN 'SECURITY DEFINER' ELSE 'SECURITY INVOKER' END",
            "PARALLEL" => "CASE p.proparallel WHEN 's' THEN 'PARALLEL SAFE' WHEN 'r' THEN 'PARALLEL RESTRICTED' ELSE 'PARALLEL UNSAFE' END",
        ], $options);
        foreach ($select as $key => $expr) {
            $select[$key] = "$expr AS \"$key\"";
        }
        $rows = get_rows('SELECT r.routine_definition AS definition, LOWER(r.external_language) AS language, ' . ($select ? implode(', ', $select) . ', ' : '') . 'r.*
FROM information_schema.routines r
LEFT JOIN pg_catalog.pg_proc p ON p.oid::text = substring(r.specific_name, \'[0-9]+$\')
WHERE r.routine_schema = current_schema() AND r.specific_name = ' . q($name));
        if (!$rows) {
            return [];
        }
        $return = $rows[0];
        $return["definition"] = trim((string)$return["definition"], "\r\n");
        $return["options"] = array_intersect_key($return, $options);
        $return["returns"] = ["type" => preg_replace('~^_(.*)~', '\1[]', (string)$return["type_udt_name"])];
        $return["fields"] = get_rows("SELECT COALESCE(parameter_name, ordinal_position::text) AS field,
	CASE data_type WHEN 'USER-DEFINED' THEN udt_name WHEN 'ARRAY' THEN substr(udt_name, 2) || '[]' ELSE data_type END AS type,
	character_maximum_length AS length, parameter_mode AS inout
FROM information_schema.parameters
WHERE specific_schema = current_schema() AND specific_name = " . q($name) . "
ORDER BY ordinal_position");
        return $return;
    }

    function routines(): array {
        return get_rows('SELECT specific_name AS "SPECIFIC_NAME", routine_type AS "ROUTINE_TYPE", routine_name AS "ROUTINE_NAME", type_udt_name AS "DTD_IDENTIFIER"
FROM information_schema.routines
WHERE routine_schema = current_schema()' . (connection()->flavor == 'cockroach' ? '' : "
AND substring(specific_name, '[0-9]+\$')::oid NOT IN (SELECT objid FROM pg_catalog.pg_depend WHERE classid = 'pg_proc'::regclass AND deptype = 'e')") . '
ORDER BY SPECIFIC_NAME');
    }

    function routine_languages(): array {
        $return = [];
        foreach (get_vals("SELECT LOWER(lanname) FROM pg_catalog.pg_language") as $lang) {
            $return[$lang] = (preg_match('~sql$~', $lang) ? "pgsql" : "txt");
        }
        return $return;
    }

    function routine_options(string $type): array {
        $cockroach = (connection()->flavor == 'cockroach');
        $security = ($cockroach ? [] : ["SECURITY" => ["SECURITY INVOKER", "SECURITY DEFINER"]]);
        if ($type == "PROCEDURE") {
            return $security;
        }
        return ["VOLATILITY" => ["VOLATILE", "STABLE", "IMMUTABLE"], "NULL_INPUT" => ["CALLED ON NULL INPUT", "RETURNS NULL ON NULL INPUT"]]
            + $security
            + ($cockroach ? [] : ["PARALLEL" => ["PARALLEL UNSAFE", "PARALLEL RESTRICTED", "PARALLEL SAFE"]]);
    }

    function routine_id(string $name, array $row): string {
        $return = [];
        foreach ($row["fields"] as $field) {
            $length = $field["length"];
            $return[] = $field["type"] . ($length ? "($length)" : "");
        }
        return idf_escape($name) . "(" . implode(", ", $return) . ")";
    }

    function last_id($result): string|int {
        $row = (is_object($result) ? $result->fetch_row() : []);
        return ($row ? $row[0] : 0);
    }

    function explain(Db $connection, string $query): Result|bool {
        return $connection->query("EXPLAIN $query");
    }

    function found_rows(array $table_status, array $where): ?int {
        if (preg_match("~ rows=([0-9]+)~", (string)get_val("EXPLAIN SELECT * FROM " . idf_escape($table_status["Name"]) . ($where ? " WHERE " . implode(" AND ", $where) : "")), $regs)) {
            return (int)$regs[1];
        }
        return null;
    }

    function types(bool $user_types = false): array {
        $cockroach = (connection()->flavor == 'cockroach');
        $typtype = ($cockroach ? "'e'" : "'b','c','d','e'" . (min_version(9.2) ? ",'r'" : ""));
        return get_key_vals("SELECT t.oid, t.typname
FROM pg_type t
WHERE t.typnamespace = " . driver()->nsOid . "
AND t.typtype IN ($typtype)" . ($cockroach ? "
AND t.typelem = 0" : "
AND (t.typrelid = 0 OR (SELECT c.relkind FROM pg_class c WHERE c.oid = t.typrelid) = 'c')
AND NOT EXISTS (SELECT 1 FROM pg_type e WHERE e.typarray = t.oid)" . ($user_types ? "" : "
AND t.oid NOT IN (SELECT objid FROM pg_catalog.pg_depend WHERE classid = 'pg_type'::regclass AND deptype = 'e')")) . "
ORDER BY t.typname");
    }

    function type_values($oid): string {
        $values = get_vals("SELECT enumlabel FROM pg_enum WHERE enumtypid = $oid ORDER BY enumsortorder");
        return ($values ? "'" . implode("', '", array_map('addslashes', $values)) . "'" : "");
    }

    function collation_name(string $col): string {
        return (min_version(9.1) ? "(SELECT collname FROM pg_collation WHERE oid = $col AND collname != 'default')" : "NULL");
    }

    function type_definition($oid): array {
        $type = first(get_rows("SELECT typtype, typisdefined::int AS defined, typrelid FROM pg_type WHERE oid = $oid"));
        $return = ["kind" => ($type ? $type["typtype"] : ""), "definition" => ""];
        if (!$type || !$type["defined"]) {
            return $return;
        }
        switch ($return["kind"]) {
            case 'e':
                $values = get_vals("SELECT enumlabel FROM pg_enum WHERE enumtypid = $oid ORDER BY enumsortorder");
                $return["definition"] = "AS ENUM (" . implode(", ", array_map('Adminer\q', $values)) . ")";
                break;
            case 'c':
                $columns = [];
                foreach (get_rows("SELECT attname, format_type(atttypid, atttypmod) AS full_type, " . collation_name("attcollation") . " AS collation
FROM pg_attribute
WHERE attrelid = $type[typrelid] AND attnum > 0 AND NOT attisdropped
ORDER BY attnum") as $row) {
                    $columns[] = idf_escape($row["attname"]) . " $row[full_type]" . ($row["collation"] ? " COLLATE " . idf_escape($row["collation"]) : "");
                }
                $return["definition"] = "AS (\n\t" . implode(",\n\t", $columns) . "\n)";
                break;
            case 'd':
                $domain = first(get_rows("SELECT format_type(typbasetype, typtypmod) AS base, typnotnull::int AS notnull, typdefault, " . collation_name("typcollation") . " AS collation
FROM pg_type WHERE oid = $oid"));
                $return["definition"] = "AS $domain[base]" . ($domain["collation"] ? " COLLATE " . idf_escape($domain["collation"]) : "") . ($domain["typdefault"] != "" ? " DEFAULT $domain[typdefault]" : "") . ($domain["notnull"] ? " NOT NULL" : "");
                foreach (get_rows("SELECT conname, pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE contypid = $oid AND contype != 'n' ORDER BY conname") as $row) {
                    $return["definition"] .= " CONSTRAINT " . idf_escape($row["conname"]) . " $row[definition]";
                }
                break;
            case 'r':
                $range = first(get_rows("SELECT format_type(rngsubtype, NULL) AS subtype,
(SELECT opcname FROM pg_opclass WHERE oid = rngsubopc) AS subtype_opclass,
" . collation_name("rngcollation") . " AS collation,
NULLIF(rngcanonical, 0)::regproc::text AS canonical,
NULLIF(rngsubdiff, 0)::regproc::text AS subtype_diff" . (min_version(14) ? ",
(SELECT typname FROM pg_type WHERE oid = rngmultitypid) AS multirange_type_name" : "") . "
FROM pg_range WHERE rngtypid = $oid"));
                $options = [];
                foreach (["subtype" => 0, "subtype_opclass" => 1, "collation" => 1, "canonical" => 0, "subtype_diff" => 0, "multirange_type_name" => 1] as $key => $escape) {
                    if (($range[$key] ?? '') != "") {
                        $options[] = strtoupper($key) . " = " . ($escape ? idf_escape($range[$key]) : $range[$key]);
                    }
                }
                $return["definition"] = "AS RANGE (" . implode(", ", $options) . ")";
                break;
        }
        return $return;
    }

    function schemas(): array {
        return get_vals("SELECT nspname FROM pg_namespace ORDER BY nspname");
    }

    function get_schema(): string {
        if (($_GET["ns"] ?? "") != "") {
            return $_GET["ns"];
        }
        return (string)get_val("SELECT current_schema()");
    }

    function set_schema(string $schema, ?Db $connection2 = null): bool {
        $_GET["ns"] = $schema;
        $conn = connection($connection2);
        $return = get_val("SELECT set_config('search_path', " . q(idf_escape($schema)) . ", false) FROM pg_namespace WHERE nspname = " . q($schema), 0, $conn);
        if ($return !== false && $return !== null) {
            $conn->select_schema($schema);
        }
        driver()->setUserTypes(types(true));
        return (bool)$return;
    }

    function schema_comment(string $schema): string {
        return (string)get_val("SELECT obj_description(oid, 'pg_namespace') FROM pg_namespace WHERE nspname = " . q($schema));
    }

    function set_schema_comment(string $schema, string $comment): bool {
        return (bool)queries("COMMENT ON SCHEMA " . idf_escape($schema) . " IS " . q($comment));
    }

    function drop_sql(array $tables): string {
        $return = "";
        foreach (drop_kinds($tables) as $kind => $items) {
            $return .= "DROP $kind IF EXISTS " . implode(", ", $items) . ";\n";
        }
        return ($return ? "$return\n" : "");
    }

    function foreign_keys_sql(string $table): string {
        $return = "";
        $fks = foreign_keys($table);
        ksort($fks);
        $inherited = (min_version(11) ? array_flip(get_vals("SELECT conname FROM pg_constraint WHERE conrelid = " . driver()->tableOid($table) . " AND contype = 'f' AND conparentid != 0")) : []);
        $only = (driver()->partitionsInfo($table) ? "" : "ONLY ");
        foreach (array_diff_key($fks, $inherited) as $name => $fk) {
            $return .= "ALTER TABLE $only" . table($table) . " ADD CONSTRAINT " . idf_escape($name) . " " . preg_replace_callback('~( REFERENCES )([^(.]+)\(~', function (array $match) {
                return $match[1] . table(idf_unescape($match[2])) . "(";
            }, $fk["definition"]) . ";\n";
        }
        return ($return ? "$return\n" : $return);
    }

    function indexes_sql(string $table, string $primary = ""): string {
        $return = "";
        $query = "SELECT indexdef, quote_ident(schemaname) || '.' || quote_ident(tablename) AS qualified, quote_ident(current_database()) AS db
FROM pg_catalog.pg_indexes
WHERE schemaname = current_schema() AND tablename = " . q($table) . ($primary != "" ? " AND indexname != " . q($primary) : "") . (min_version(11) ? "
AND NOT EXISTS (SELECT 1 FROM pg_inherits WHERE inhrelid = (quote_ident(schemaname) || '.' || quote_ident(indexname))::regclass)" : "");
        foreach (get_rows($query, null, "-- ") as $row) {
            $return .= "\n\n" . str_replace([" $row[db].$row[qualified] USING ", " $row[qualified] USING "], " " . table($table) . " USING ", $row["indexdef"]) . ";";
        }
        return $return;
    }

    function create_sql(string $table, $auto_increment, string $style): string {
        $columns = [];
        $sequences = [];
        $seqAlter = [];
        $seqReset = [];
        $status = table_status1($table);
        if (is_view($status)) {
            $view = view($table);
            $create = "CREATE " . strtoupper($status["Engine"]) . " " . table($table) . " AS " . rtrim($view["select"], ";") . ";";
            return rtrim($create . indexes_sql($table), ';');
        }
        $fields = fields($table);
        if (count($status) < 2 || empty($fields)) {
            return "";
        }
        $comments = ($status['Comment'] ? "\n\nCOMMENT ON TABLE " . table($status['Name']) . " IS " . q($status['Comment']) . ";" : "");
        foreach ($fields as $col => $field) {
            if ($field['comment']) {
                $comments .= "\n\nCOMMENT ON COLUMN " . table($status['Name']) . "." . idf_escape($col) . " IS " . q($field['comment']) . ";";
            }
        }
        $partInfo = driver()->partitionsInfo($status['Name']);
        $partClause = ($partInfo ? "\nPARTITION BY $partInfo[partition_by]($partInfo[partition])" : "");
        if (($status['partition_of'] ?? '') != "") {
            $oid = driver()->tableOid($table);
            $checks = get_vals("SELECT 'CONSTRAINT ' || quote_ident(conname) || ' ' || pg_get_constraintdef(oid)
FROM pg_constraint
WHERE conrelid = $oid AND contype = 'c' AND conislocal
ORDER BY conname");
            $return = "CREATE TABLE " . table($status['Name']) . " PARTITION OF " . table($status['partition_of'])
                . ($checks ? " (\n    " . implode(",\n    ", $checks) . "\n)" : "")
                . " " . get_val("SELECT pg_get_expr(relpartbound, oid) FROM pg_class WHERE oid = $oid") . "$partClause;$comments" . indexes_sql($table);
            return rtrim($return, ';');
        }
        $return = "CREATE TABLE " . table($status['Name']) . " (\n    ";
        $quotedTable = q(table($status['Name']));
        foreach ($fields as $field) {
            $defaultSeq = "";
            if ($field['default'] == "nextval('$status[Name]_$field[field]_seq')") {
                $defaultSeq = table("$status[Name]_$field[field]_seq");
                $field['default'] = null;
                $field['full_type'] = preg_replace('~int(eger)?~', 'serial', $field['full_type']);
            }
            $colSql = idf_escape($field['field']) . ' ' . full_type_sql($field) . preg_replace_callback('~(nextval\(\')([^.\']+)\'~', function (array $match) {
                return $match[1] . str_replace("'", "''", table(idf_unescape($match[2]))) . "'";
            }, default_value($field)) . ($field['null'] ? "" : " NOT NULL");
            $columns[] = $colSql;
            if (preg_match('~nextval\(\'([^\']+)\'\)~', (string)$field['default'], $regs)) {
                $seq = $regs[1];
                $seqInfo = first(get_rows((min_version(10)
                    ? "SELECT *, cache_size AS cache_value FROM pg_sequences WHERE schemaname = current_schema() AND sequencename = " . q(idf_unescape($seq))
                    : "SELECT * FROM $seq"), null, "-- "));
                $seqTable = table(idf_unescape($seq));
                $sequences[] = ($style == "DROP+CREATE" ? "DROP SEQUENCE IF EXISTS $seqTable;\n" : "")
                    . "CREATE SEQUENCE $seqTable INCREMENT $seqInfo[increment_by] MINVALUE $seqInfo[min_value] MAXVALUE $seqInfo[max_value] CACHE $seqInfo[cache_value];";
                if (get_val("SELECT pg_get_serial_sequence($quotedTable, " . q($field['field']) . ")")) {
                    $seqAlter[] = "\n\nALTER SEQUENCE $seqTable OWNED BY " . table($status['Name']) . "." . idf_escape($field['field']) . ";";
                }
                if ($auto_increment) {
                    $seqReset[] = $seqTable;
                }
            } elseif ($auto_increment && $field['auto_increment']) {
                $seq = ($defaultSeq ? "" : get_val("SELECT pg_get_serial_sequence($quotedTable, " . q($field['field']) . ")::regclass"));
                $seqReset[] = ($seq ? table(idf_unescape($seq)) : $defaultSeq);
            }
        }
        if (!empty($sequences)) {
            $return = implode("\n\n", $sequences) . "\n\n$return";
        }
        $primary = "";
        foreach (indexes($table) as $indexName => $index) {
            if ($index['type'] == 'PRIMARY') {
                $primary = $indexName;
                $columns[] = "CONSTRAINT " . idf_escape($indexName) . " PRIMARY KEY (" . implode(', ', array_map('Adminer\idf_escape', $index['columns'])) . ")";
            }
        }
        foreach (driver()->checkConstraints($table) as $checkName => $checkClause) {
            $columns[] = "CONSTRAINT " . idf_escape($checkName) . " CHECK ($checkClause)";
        }
        $return .= implode(",\n    ", $columns) . "\n)";
        $return .= $partClause;
        $return .= (min_version(12) ? "" : "\nWITH (oids = " . ($status['Oid'] ? 'true' : 'false') . ")") . ";";
        $return .= implode($seqAlter);
        $return .= $comments;
        $return .= indexes_sql($table, $primary);
        foreach (array_filter($seqReset) as $seqTable) {
            $seqVal = first(get_rows("SELECT last_value, is_called::int FROM $seqTable", null, "-- "));
            if ($seqVal['is_called'] ?? false) {
                $return .= "\n\nDO \$\$ BEGIN PERFORM setval(" . q($seqTable) . ", $seqVal[last_value]); END \$\$;";
            }
        }
        return rtrim($return, ';');
    }

    function truncate_sql(string $table): string {
        return "TRUNCATE " . table($table);
    }

    function truncate_all_sql(array $tables): string {
        return ($tables ? "TRUNCATE " . implode(", ", array_map('Adminer\table', $tables)) . ";\n\n" : "");
    }

    function trigger_sql(string $table): string {
        $status = table_status1($table);
        $return = "";
        $inherited = (min_version(13) ? array_flip(get_vals("SELECT tgname FROM pg_trigger WHERE tgrelid = " . driver()->tableOid($table) . " AND tgparentid != 0")) : []);
        foreach (array_diff_key(triggers($table), $inherited) as $name => $val) {
            $trigger = trigger($name, $status['Name']);
            $return .= "\nCREATE TRIGGER " . idf_escape($trigger['Trigger']) . " $trigger[Timing] $trigger[Event] ON " . table($status['Name']) . " $trigger[Type] $trigger[Statement];;\n";
        }
        return $return;
    }

    function use_sql(string $database, string $style = ""): string {
        $name = idf_escape($database);
        $return = "";
        if (preg_match('~CREATE~', $style)) {
            if ($style == "DROP+CREATE") {
                $return = "DROP DATABASE IF EXISTS $name;\n";
            }
            $return .= "CREATE DATABASE $name;\n";
        }
        return "$return\\connect $name";
    }

    function use_schema_sql(string $schema, string $style): string {
        $name = idf_escape($schema);
        $return = "";
        if (preg_match('~CREATE~', $style)) {
            if ($style == "DROP+CREATE") {
                $return = "DROP SCHEMA IF EXISTS $name CASCADE;\n";
            }
            $return .= "CREATE SCHEMA IF NOT EXISTS $name;\n";
            $comment = schema_comment($schema);
            if ($comment != "") {
                $return .= "COMMENT ON SCHEMA $name IS " . q($comment) . ";\n";
            }
        }
        return $return . "SET search_path TO $name";
    }

    function show_variables(): array {
        return get_rows("SHOW ALL");
    }

    function process_list(): array {
        return get_rows("SELECT * FROM pg_stat_activity ORDER BY " . (min_version(9.2) ? "pid" : "procpid"));
    }

    function convert_field(array $field): ?string {
        if (preg_match('~^(geometry|geography)$~', $field["type"]) && strpos($field["full_type"], "[") === false) {
            return "ST_AsEWKT(" . idf_escape($field["field"]) . ")";
        }
        return null;
    }

    function unconvert_field(array $field, string $return): string {
        return (!empty($field["composite"]) ? "$return::" . full_type_sql($field) : $return);
    }

    function support(string $feature): bool {
        return (bool)preg_match('~^(check|columns|comment|database|drop_col|dump|descidx|fast_status|indexes|kill|partial_indexes|routine|scheme|sequence|sql|table|trigger|type|variables|view'
            . (min_version(9.3) ? '|materializedview' : '')
            . (min_version(11) ? '|procedure' : '')
            . (connection()->flavor == 'cockroach' ? '' : '|deferrable')
            . (connection()->flavor == 'cockroach' ? '' : '|transaction_ddl')
            . (connection()->flavor == 'cockroach' || !min_version(9.1) ? '' : '|extension')
            . (connection()->flavor == 'cockroach' || !min_version(9.2) ? '' : '|concurrent_indexes')
            . (connection()->flavor == 'cockroach' ? '' : '|processlist')
            . ')$~', $feature);
    }

    function kill_process(string $val): bool {
        return (bool)queries("SELECT pg_terminate_backend(" . number($val) . ")");
    }

    function max_connections(): string {
        return (string)get_val("SHOW max_connections");
    }
}

<?php

final class PagecoreWordPressSqlDump {
    /**
     * Canonical WordPress column order for every table the importer reads.
     *
     * mysqldump emits bare `INSERT INTO `t` VALUES (...)` tuples in schema
     * order, so the importer addresses fields positionally. phpMyAdmin — the
     * exporter most shared hosts offer — emits an explicit column list instead,
     * and may append site-specific columns (for example `blog_id` on Yoast's
     * primary-term table). Mapping the declared list onto this canonical order
     * keeps those positional readers correct for either exporter.
     */
    private static $schemas = array(
        'posts' => array('ID', 'post_author', 'post_date', 'post_date_gmt', 'post_content', 'post_title',
            'post_excerpt', 'post_status', 'comment_status', 'ping_status', 'post_password', 'post_name',
            'to_ping', 'pinged', 'post_modified', 'post_modified_gmt', 'post_content_filtered', 'post_parent',
            'guid', 'menu_order', 'post_type', 'post_mime_type', 'comment_count'),
        'postmeta' => array('meta_id', 'post_id', 'meta_key', 'meta_value'),
        'terms' => array('term_id', 'name', 'slug', 'term_group'),
        'term_taxonomy' => array('term_taxonomy_id', 'term_id', 'taxonomy', 'description', 'parent', 'count'),
        'term_relationships' => array('object_id', 'term_taxonomy_id', 'term_order'),
        'options' => array('option_id', 'option_name', 'option_value', 'autoload'),
        'yoast_primary_term' => array('id', 'post_id', 'term_id', 'taxonomy', 'created_at', 'updated_at'),
    );

    /** Map prefixed table names to their canonical column order. */
    public static function wordPressSchemas($prefix) {
        $map = array();
        foreach (self::$schemas as $name => $columns) { $map[$prefix . $name] = $columns; }
        return $map;
    }

    public static function rows($sql, $table, ?array $canonicalColumns = null) {
        $handle = fopen('php://memory', 'w+b');
        if ($handle === false) { throw new RuntimeException('could not open SQL stream'); }
        try {
            if (fwrite($handle, $sql) !== strlen($sql) || !rewind($handle)) {
                throw new RuntimeException('could not read SQL stream');
            }
            return self::streamRows($handle, array($table), strlen($sql), array($table => $canonicalColumns), false)[$table];
        } finally { fclose($handle); }
    }

    private static function appendStatement($sql, $complete, $overflow, array &$result, array $schemas) {
        if (!preg_match('~\A(?:INSERT|REPLACE)\b~i', $sql)) { return; }
        $identifier = '(?:`[^`]+`|[a-z0-9_]+)';
        $header = '~\A(INSERT|REPLACE)\s+(?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\s+)*'
            . '(?:INTO\s+)?(?:' . $identifier . '\s*\.\s*)?(' . $identifier . ')(?=\s|\(|\z)~i';
        if (!preg_match($header, $sql, $match)) { throw new RuntimeException('could not identify SQL INSERT table'); }
        $table = trim($match[2], '`');
        if (!array_key_exists($table, $result)) { return; }
        if ($overflow) { throw new RuntimeException('SQL INSERT exceeds configured statement bound for ' . $table); }
        if (!$complete) { throw new RuntimeException('unterminated SQL INSERT statement for ' . $table); }
        if (strcasecmp($match[1], 'INSERT') !== 0
            || !preg_match('~\G\s*(?:\(([^()]*)\))?\s*VALUES\b\s*~i', $sql, $values, 0, strlen($match[0]))) {
            throw new RuntimeException('unsupported SQL INSERT format for ' . $table . '; expected INSERT ... VALUES');
        }
        $canonical = $schemas[$table] ?? null;
        $declared = isset($values[1]) ? self::columnNames($values[1]) : null;
        $length = strlen($sql);
        $offset = strlen($match[0]) + strlen($values[0]);
        do {
            $offset += strspn($sql, " \t\r\n\v\f", $offset);
            if (($sql[$offset] ?? null) !== '(') { throw new RuntimeException('malformed SQL tuple for ' . $table); }
            $start = ++$offset;
            $depth = 1;
            $quoted = false;
            for (; $offset < $length; $offset++) {
                $character = $sql[$offset];
                if ($quoted && $character === '\\') { $offset++; continue; }
                if ($character === "'") { $quoted = !$quoted; continue; }
                if ($quoted) { continue; }
                if ($character === '(') { $depth++; }
                if ($character === ')' && --$depth === 0) { break; }
            }
            if ($depth !== 0 || $quoted) { throw new RuntimeException('unterminated SQL tuple for ' . $table); }
            $tuple = substr($sql, $start, $offset - $start);
            $result[$table][] = $declared !== null && $canonical !== null
                ? self::remapTuple($tuple, $declared, $canonical, $table)
                : $tuple;
            $offset++;
            $offset += strspn($sql, " \t\r\n\v\f", $offset);
            if ($offset === $length) { return; }
            if ($sql[$offset] !== ',') { throw new RuntimeException('unsupported SQL INSERT suffix for ' . $table); }
            $offset++;
        } while (true);
    }

    /** Split a declared `(`a`, `b`)` list into lower-cased column names. */
    private static function columnNames($raw) {
        $names = array();
        foreach (explode(',', $raw) as $name) { $names[] = strtolower(trim(trim($name), '`"')); }
        return $names;
    }

    /**
     * Reorder one tuple's raw fields from the statement's declared columns into
     * canonical schema order. Columns the dump omits become empty strings so
     * positional readers keep receiving a full, well-typed tuple.
     */
    private static function remapTuple($tuple, array $declared, array $canonicalColumns, $table) {
        $fields = self::fields($tuple);
        if (count($fields) !== count($declared)) {
            throw new RuntimeException('column count does not match the declared list for ' . $table);
        }
        $byName = array();
        foreach ($declared as $index => $name) { $byName[$name] = $fields[$index]; }
        $ordered = array();
        foreach ($canonicalColumns as $name) {
            $name = strtolower($name);
            $ordered[] = array_key_exists($name, $byName) ? $byName[$name] : "''";
        }
        return implode(',', $ordered);
    }

    public static function fields($row) {
        $fields = array(); $cur = ''; $inq = false; $esc = false;
        $len = strlen($row);
        for ($i = 0; $i < $len; $i++) {
            $ch = $row[$i];
            if ($esc) { $cur .= $ch; $esc = false; continue; }
            if ($ch === '\\') { $cur .= $ch; $esc = true; continue; }
            if ($ch === "'") { $inq = !$inq; $cur .= $ch; continue; }
            if ($ch === ',' && !$inq) { $fields[] = $cur; $cur = ''; continue; }
            $cur .= $ch;
        }
        if ($inq || $esc) { throw new RuntimeException('unterminated SQL field'); }
        $fields[] = $cur;
        return $fields;
    }

    public static function value($raw) {
        $raw = trim($raw);
        if ($raw === 'NULL') { return null; }
        if (strlen($raw) >= 2 && $raw[0] === "'" && substr($raw, -1) === "'") { $raw = substr($raw, 1, -1); }
        return strtr($raw, array("\\'" => "'", '\\"' => '"', '\\n' => "\n", '\\r' => "\r",
            '\\t' => "\t", '\\0' => "\0", '\\Z' => "\x1a", '\\\\' => '\\'));
    }

    public static function rowsFromFile($path, array $tables, $maxStatementBytes, array $schemas = array()) {
        $handle = fopen($path, 'rb');
        if ($handle === false) { throw new RuntimeException('could not open SQL dump'); }
        try { return self::streamRows($handle, $tables, $maxStatementBytes, $schemas); }
        finally { fclose($handle); }
    }

    /** Scan SQL statement boundaries while retaining at most one bounded prefix. */
    private static function streamRows($handle, array $tables, $maxStatementBytes, array $schemas, $requireTerminator = true) {
        $result = array_fill_keys($tables, array());
        $statement = $tail = $quote = $comment = '';
        $escaped = $overflow = false;
        $first = true;
        do {
            $chunk = fread($handle, 8192);
            if ($chunk === false || ($chunk === '' && !feof($handle))) { throw new RuntimeException('failed while reading SQL dump'); }
            if ($first && str_starts_with($chunk, "\xEF\xBB\xBF")) { $chunk = substr($chunk, 3); }
            $first = false;
            $chunk = $tail . $chunk;
            // Hold enough lookahead to recognize comment delimiters across reads.
            $limit = strlen($chunk) - (feof($handle) ? 0 : 2);
            for ($i = 0; $i < $limit; $i++) {
                $ch = $chunk[$i];
                $next = $chunk[$i + 1] ?? '';
                if ($comment === 'block') {
                    if ($ch === '*' && $next === '/') { $comment = ''; $i++; }
                    continue;
                }
                if ($comment === 'line') {
                    if ($ch !== "\n" && $ch !== "\r") { continue; }
                    $comment = '';
                }
                if ($quote !== '') {
                    if ($escaped) { $escaped = false; }
                    elseif ($ch === '\\') { $escaped = true; }
                    elseif ($ch === $quote) { $quote = ''; }
                } elseif ($ch === ';') {
                    self::appendStatement($statement, true, $overflow, $result, $schemas);
                    $statement = '';
                    $overflow = false;
                    continue;
                } elseif ($ch === "'" || $ch === '"' || $ch === '`') {
                    $quote = $ch;
                } elseif ($ch === '/' && $next === '*') {
                    $comment = 'block';
                    $ch = ' ';
                    $i++;
                } elseif ($ch === '#' || ($ch === '-' && $next === '-' && ctype_space($chunk[$i + 2] ?? ''))) {
                    $comment = 'line';
                    continue;
                }
                if ($overflow || ($statement === '' && ctype_space($ch))) { continue; }
                if (strlen($statement) === $maxStatementBytes) { $overflow = true; continue; }
                $statement .= $ch;
            }
            $tail = substr($chunk, $i);
        } while (!feof($handle));
        self::appendStatement($statement, !$requireTerminator, $overflow, $result, $schemas);
        return $result;
    }
}

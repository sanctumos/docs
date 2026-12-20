<?php
// Sanctum Docs - SQLite FTS5 search (bm25 ranking, snippets, folder:/title: filter tokens) and full reindex.
//
// Only live (non-trashed) documents are indexed. Items never contain the body; they carry a snippet
// (HTML-escaped with <mark> highlights, or a plain excerpt when $opts['snippets_only'] is true).

require_once __DIR__ . '/documents.php';

const DOCS_SEARCH_MARK_OPEN = "\u{E000}";
const DOCS_SEARCH_MARK_CLOSE = "\u{E001}";
const DOCS_SEARCH_DEFAULT_LIMIT = 20;
const DOCS_SEARCH_MAX_LIMIT = 100;
const DOCS_SEARCH_MAX_TERMS = 32;
const DOCS_SEARCH_PLAIN_EXCERPT_CHARS = 200;

/**
 * Split folder: and title: filter tokens from free text.
 *
 * @return array{text:string,filters:array{folder:?string,title:?string}}
 */
function docsParseSearchQuery(string $rawQuery): array
{
    $filters = ['folder' => null, 'title' => null];
    $text = preg_replace_callback(
        '/(?<!\S)(folder|title):("([^"]*)"|\S*)/iu',
        static function (array $m) use (&$filters): string {
            $val = trim(isset($m[3]) && $m[3] !== '' ? $m[3] : trim($m[2], '"'));
            if ($val !== '') {
                $filters[strtolower($m[1])] = mb_strtolower($val);
            }
            return ' ';
        },
        $rawQuery
    ) ?? $rawQuery;
    return ['text' => trim((string)preg_replace('/\s+/u', ' ', $text)), 'filters' => $filters];
}

/**
 * Turn arbitrary text into a safe FTS5 MATCH expression (implicit AND of quoted terms/phrases).
 * Operators, column filters and stray punctuation are inert. A trailing * on a word means prefix search.
 */
function docsSanitizeFtsQuery(string $text): string
{
    $parts = [];
    if (!preg_match_all('/"([^"]*)"|(\S+)/u', $text, $m, PREG_SET_ORDER)) {
        return '';
    }
    foreach ($m as $t) {
        $isPhrase = !isset($t[2]);
        $raw = $isPhrase ? $t[1] : $t[2];
        $prefix = !$isPhrase && str_ends_with($raw, '*');
        $clean = trim((string)preg_replace('/[^\p{L}\p{N}_]+/u', ' ', $raw));
        if ($clean === '') {
            continue;
        }
        $parts[] = '"' . $clean . '"' . ($prefix ? '*' : '');
        if (count($parts) >= DOCS_SEARCH_MAX_TERMS) {
            break;
        }
    }
    return implode(' ', $parts);
}

function docsRenderHighlightedSnippet(string $s): string
{
    $s = htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return str_replace([DOCS_SEARCH_MARK_OPEN, DOCS_SEARCH_MARK_CLOSE], ['<mark>', '</mark>'], $s);
}

function docsPlainExcerpt(string $s): string
{
    $s = trim((string)preg_replace('/\s+/u', ' ', str_replace([DOCS_SEARCH_MARK_OPEN, DOCS_SEARCH_MARK_CLOSE], '', $s)));
    return mb_strlen($s) > DOCS_SEARCH_PLAIN_EXCERPT_CHARS ? mb_substr($s, 0, DOCS_SEARCH_PLAIN_EXCERPT_CHARS) . '…' : $s;
}

/**
 * Ranked search over live documents.
 *
 * $opts: limit (1..100, default 20), offset, snippets_only (bool), folder_id (scope to one folder),
 * folder / title (same semantics as the inline tokens). An empty query with no filters returns no items.
 *
 * @return array{items:list<array<string,mixed>>,total:int,filters:array<string,mixed>,query:string}
 */
function docsSearchDocuments(PDO $pdo, string $rawQuery, array $opts = []): array
{
    $parsed = docsParseSearchQuery($rawQuery);
    $f = $parsed['filters'];
    $present = static fn(string $k): bool => isset($opts[$k]) && $opts[$k] !== '' && $opts[$k] !== [];
    foreach (['folder', 'title'] as $k) {
        if ($present($k) && is_string($opts[$k])) {
            $f[$k] = mb_strtolower(trim($opts[$k]));
        }
    }
    $folderId = $present('folder_id') && is_numeric($opts['folder_id']) ? (int)$opts['folder_id'] : null;
    $f['folder_id'] = $folderId;

    $limit = $present('limit') && is_numeric($opts['limit']) ? max(1, min(DOCS_SEARCH_MAX_LIMIT, (int)$opts['limit'])) : DOCS_SEARCH_DEFAULT_LIMIT;
    $offset = $present('offset') && is_numeric($opts['offset']) ? max(0, (int)$opts['offset']) : 0;
    $snippetsOnly = !empty($opts['snippets_only']);

    $match = docsSanitizeFtsQuery($parsed['text']);
    if ($match === '' && $f['folder'] === null && $f['title'] === null && $folderId === null) {
        return ['items' => [], 'total' => 0, 'filters' => $f, 'query' => $parsed['text']];
    }

    $where = ['d.trashed_at IS NULL'];
    $params = [];
    if ($folderId !== null) {
        $where[] = 'd.folder_id = :fid';
        $params[':fid'] = $folderId;
    }
    if ($f['folder'] !== null) {
        $path = '/' . trim($f['folder'], '/');
        $esc = static fn(string $s): string => str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
        $where[] = "(lower(f.directory_path) = :fp OR lower(f.directory_path) = :fp2 OR lower(f.directory_path) LIKE :fpl ESCAPE '\\' OR lower(f.directory_path) LIKE :fpl2 ESCAPE '\\')";
        $params[':fp'] = $path;
        $params[':fp2'] = ltrim($path, '/');
        $params[':fpl'] = $esc($path) . '/%';
        $params[':fpl2'] = $esc(ltrim($path, '/')) . '/%';
    }
    if ($f['title'] !== null) {
        $where[] = "instr(lower(d.title), :ti) > 0";
        $params[':ti'] = $f['title'];
    }
    $whereSql = implode(' AND ', $where);

    if ($match !== '') {
        $from = 'FROM documents_fts JOIN documents d ON d.id = documents_fts.document_id JOIN folders f ON f.id = d.folder_id';
        $whereSql .= ' AND documents_fts MATCH :match';
        $params[':match'] = $match;
        $select = "d.id, d.folder_id, d.slug, d.title, d.updated_at, f.directory_path AS folder_path,
                   bm25(documents_fts, 0.0, 5.0, 1.0, 2.0) AS score,
                   snippet(documents_fts, 2, '" . DOCS_SEARCH_MARK_OPEN . "', '" . DOCS_SEARCH_MARK_CLOSE . "', '…', 24) AS snip,
                   snippet(documents_fts, 1, '" . DOCS_SEARCH_MARK_OPEN . "', '" . DOCS_SEARCH_MARK_CLOSE . "', '…', 24) AS tsnip,
                   substr(d.body_md, 1, 400) AS lead";
        $order = 'score ASC, d.updated_at DESC, d.id DESC';
    } else {
        $from = 'FROM documents d JOIN folders f ON f.id = d.folder_id';
        $select = "d.id, d.folder_id, d.slug, d.title, d.updated_at, f.directory_path AS folder_path, 0.0 AS score,
                   substr(d.body_md, 1, 400) AS snip, d.title AS tsnip, substr(d.body_md, 1, 400) AS lead";
        $order = 'd.updated_at DESC, d.id DESC';
    }

    $cnt = $pdo->prepare("SELECT COUNT(*) $from WHERE $whereSql");
    $cnt->execute($params);
    $total = (int)$cnt->fetchColumn();

    $stmt = $pdo->prepare("SELECT $select $from WHERE $whereSql ORDER BY $order LIMIT $limit OFFSET $offset");
    $stmt->execute($params);

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $snip = (string)$r['snip'];
        $hasMark = str_contains($snip, DOCS_SEARCH_MARK_OPEN);
        if (!$hasMark && $match !== '') {
            // Hit was in title or folder_path only: show the title highlight if any, else the body lead.
            $snip = str_contains((string)$r['tsnip'], DOCS_SEARCH_MARK_OPEN) ? (string)$r['tsnip'] : (string)$r['lead'];
        }
        $items[] = [
            'id' => (int)$r['id'],
            'document_id' => (int)$r['id'],
            'folder_id' => (int)$r['folder_id'],
            'folder_path' => $r['folder_path'],
            'slug' => $r['slug'],
            'title' => $r['title'],
            'updated_at' => $r['updated_at'],
            'score' => $match !== '' ? round(-(float)$r['score'], 6) : 0.0,
            'snippet' => $snippetsOnly ? docsPlainExcerpt($snip) : docsRenderHighlightedSnippet($snip),
            'snippet_format' => $snippetsOnly ? 'text' : 'html',
        ];
    }

    return ['items' => $items, 'total' => $total, 'filters' => $f, 'query' => $parsed['text']];
}

/**
 * Rebuild documents_fts from live documents only. Idempotent.
 *
 * @return array{documents:int,fts_rows:int}
 */
function docsReindexAllFts(PDO $pdo): array
{
    $pdo->beginTransaction();
    try {
        $pdo->exec('DELETE FROM documents_fts');
        $ids = $pdo->query('SELECT id FROM documents WHERE trashed_at IS NULL ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            docsFtsSync((int)$id, $pdo);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return [
        'documents' => count($ids),
        'fts_rows' => (int)$pdo->query('SELECT COUNT(*) FROM documents_fts')->fetchColumn(),
    ];
}

<?php
/* GET /api/semantic_search.php?q=&program=&year=&agenda=
   Ranks active research using cached all-MiniLM-L6-v2 embeddings. */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
requirePermission('search_semantic');

$q = trim($_GET['q'] ?? '');
if ($q === '') jsonResponse(['ok' => false, 'msg' => 'Enter a search question.'], 422);
if (strlen($q) > 400) jsonResponse(['ok' => false, 'msg' => 'Search questions must be 400 characters or fewer.'], 422);

$program = trim($_GET['program'] ?? '');
$year    = trim($_GET['year'] ?? '');
$agenda  = trim($_GET['agenda'] ?? '');
$author  = trim($_GET['author'] ?? '');
$keyword = trim($_GET['keyword'] ?? '');
$access  = trim($_GET['access'] ?? '');
$model   = SEMANTIC_MODEL_NAME;

$sql = "SELECT rw.research_id, rw.research_title, rw.abstract, rw.keywords,
               rw.year_completed, rw.access_status::text AS access_status, p.prog_code, p.prog_name,
               STRING_AGG(DISTINCT ra.agenda_title, ', ') AS agenda,
               STRING_AGG(DISTINCT au.author_name, ' · ') AS authors,
               re.chunk_text AS embedded_text, re.embedding
        FROM research_work rw
        JOIN program p ON p.prog_id = rw.prog_id
        LEFT JOIN research_agenda_tag rt ON rt.research_id = rw.research_id
        LEFT JOIN research_agenda ra ON ra.agenda_id = rt.agenda_id
        LEFT JOIN research_author au ON au.research_id = rw.research_id
        LEFT JOIN research_embedding re
          ON re.research_id = rw.research_id AND re.chunk_index = 0 AND re.model_name = ?
        WHERE rw.work_status = 'active'";
$params = [$model];

if ($program !== '') { $sql .= " AND p.prog_code = ?";       $params[] = $program; }
if ($year !== '')    { $sql .= " AND rw.year_completed = ?"; $params[] = (int) $year; }
if ($author !== '') {
    $authorId = filter_var($author, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$authorId) jsonResponse(['ok'=>false, 'msg'=>'Choose a valid author filter.'], 422);
    $sql .= " AND EXISTS (SELECT 1 FROM research_author author_filter
                          WHERE author_filter.research_id = rw.research_id
                            AND author_filter.author_user_id = ?)";
    $params[] = $authorId;
}
if ($keyword !== '') {
    $sql .= " AND EXISTS (SELECT 1
                          FROM regexp_split_to_table(COALESCE(rw.keywords, ''), ',') AS keyword_filter(tag)
                          WHERE lower(btrim(keyword_filter.tag)) = lower(?))";
    $params[] = $keyword;
}
if ($access !== '') {
    if (!in_array($access, ['public','restricted'], true)) {
        jsonResponse(['ok'=>false, 'msg'=>'Choose a valid access filter.'], 422);
    }
    $sql .= " AND rw.access_status = ?::access_stat_t";
    $params[] = $access;
}

$sql .= " GROUP BY rw.research_id, p.prog_code, p.prog_name, re.chunk_text, re.embedding";
if ($agenda !== '') {
    $sql .= " HAVING BOOL_OR(ra.agenda_title = ?)";
    $params[] = $agenda;
}

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

if (!$rows) {
    $pdo->prepare("INSERT INTO search_log (user_id, query_text, search_type, result_count)
                   VALUES (?,?, 'semantic', 0)")
        ->execute([$_SESSION['user_id'] ?? null, $q]);
    jsonResponse(['ok' => true, 'count' => 0, 'results' => []]);
}

$documentTexts = [];
$vectors = [];
foreach ($rows as $index => $row) {
    $text = trim(implode("\n", array_filter([
        trim((string) $row['research_title']),
        trim((string) ($row['keywords'] ?? '')),
        trim((string) ($row['abstract'] ?? '')),
    ], static fn($part) => $part !== '')));
    $rows[$index]['document_text'] = $text;
    $cached = json_decode((string) ($row['embedding'] ?? ''), true);
    if ($text !== '' && $row['embedded_text'] === $text && isSemanticVector($cached)) {
        $vectors[$index] = $cached;
    } elseif ($text !== '') {
        $documentTexts[$index] = $text;
    }
}

try {
    $queryVectors = semanticEmbeddings([$q]);
    $queryVector = $queryVectors[0];
} catch (Throwable $e) {
    semanticServiceError($e);
}

foreach (array_chunk($documentTexts, 8, true) as $batch) {
    try {
        $embeddings = semanticEmbeddings(array_values($batch));
    } catch (Throwable $e) {
        semanticServiceError($e);
    }

    $upsert = $pdo->prepare(
        "INSERT INTO research_embedding
            (research_id, chunk_index, chunk_text, embedding, model_name, dimensions)
         VALUES (?, 0, ?, CAST(? AS JSONB), ?, 384)
         ON CONFLICT (research_id, chunk_index, model_name)
         DO UPDATE SET chunk_text = EXCLUDED.chunk_text,
                       embedding = EXCLUDED.embedding,
                       dimensions = EXCLUDED.dimensions,
                       generated_at = NOW()"
    );
    $position = 0;
    foreach ($batch as $index => $text) {
        $vector = $embeddings[$position++];
        $upsert->execute([
            $rows[$index]['research_id'],
            $text,
            json_encode($vector, JSON_THROW_ON_ERROR),
            $model,
        ]);
        $vectors[$index] = $vector;
    }
}

foreach ($rows as $index => &$row) {
    $row['similarity'] = isset($vectors[$index])
        ? semanticCosineSimilarity($queryVector, $vectors[$index])
        : -1.0;
}
unset($row);

usort($rows, static function (array $a, array $b): int {
    $scoreOrder = $b['similarity'] <=> $a['similarity'];
    if ($scoreOrder !== 0) return $scoreOrder;
    $yearOrder = $b['year_completed'] <=> $a['year_completed'];
    return $yearOrder !== 0 ? $yearOrder : strcmp($a['research_title'], $b['research_title']);
});

$rows = array_slice($rows, 0, 60);
$pdo->prepare("INSERT INTO search_log (user_id, query_text, search_type, result_count)
               VALUES (?,?, 'semantic', ?)")
    ->execute([$_SESSION['user_id'] ?? null, $q, count($rows)]);

jsonResponse([
    'ok' => true,
    'count' => count($rows),
    'results' => array_map(static fn($r) => [
        'id'         => (int) $r['research_id'],
        'title'      => $r['research_title'],
        'abstract'   => $r['abstract'],
        'keywords'   => array_values(array_filter(array_map('trim', explode(',', (string) ($r['keywords'] ?? ''))), static fn($tag) => $tag !== '')),
        'authors'    => $r['authors'] ?? '',
        'program'    => $r['prog_code'],
        'programName'=> $r['prog_name'],
        'year'       => (string) $r['year_completed'],
        'agenda'     => $r['agenda'] ?? '',
        'restricted' => $r['access_status'] === 'restricted',
        'canOpen'    => canOpenFullText($pdo, (int) $r['research_id'], $r['access_status']),
        'similarity' => max(0, min(1, (float) $r['similarity'])),
    ], $rows),
]);

/** Call the local sentence-transformers service and validate its response. */
function semanticEmbeddings(array $texts): array {
    $payload = json_encode(['texts' => array_values($texts)], JSON_THROW_ON_ERROR);
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\n",
        'content' => $payload,
        'timeout' => 120,
        'ignore_errors' => true,
    ]]);
    $response = @file_get_contents(SEMANTIC_SERVICE_URL, false, $context);
    if ($response === false) {
        throw new RuntimeException('Could not connect to ' . SEMANTIC_SERVICE_URL);
    }

    $data = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
    if (isset($data['error'])) {
        throw new RuntimeException((string) $data['error']);
    }
    if (($data['model'] ?? null) !== SEMANTIC_MODEL_NAME) {
        throw new RuntimeException('The embedding service is configured to use a different model.');
    }
    if (!is_array($data['embeddings'] ?? null) || count($data['embeddings']) !== count($texts)) {
        throw new RuntimeException('The embedding service returned an invalid response.');
    }

    foreach ($data['embeddings'] as $vector) {
        if (!isSemanticVector($vector)) {
            throw new RuntimeException('The embedding service returned an unexpected vector size.');
        }
    }

    return $data['embeddings'];
}

function semanticServiceError(Throwable $error): void {
    jsonResponse([
        'ok' => false,
        'msg' => 'Semantic search is unavailable. Check that the local embedding service is running: '
            . $error->getMessage(),
    ], 503);
}

function isSemanticVector($vector): bool {
    if (!is_array($vector) || array_keys($vector) !== range(0, 383)) return false;
    foreach ($vector as $value) {
        if (!is_numeric($value) || !is_finite((float) $value)) return false;
    }
    return true;
}

/** Compute cosine similarity for normalized or unnormalized 384-value vectors. */
function semanticCosineSimilarity(array $left, array $right): float {
    $dot = 0.0;
    $leftNorm = 0.0;
    $rightNorm = 0.0;
    for ($i = 0; $i < 384; $i++) {
        $a = (float) $left[$i];
        $b = (float) $right[$i];
        $dot += $a * $b;
        $leftNorm += $a * $a;
        $rightNorm += $b * $b;
    }
    if ($leftNorm === 0.0 || $rightNorm === 0.0) return 0.0;
    return $dot / (sqrt($leftNorm) * sqrt($rightNorm));
}

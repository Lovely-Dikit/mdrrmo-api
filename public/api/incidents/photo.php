<?php
declare(strict_types=1);

/**
 * Stream an incident photo from the existing private Supabase Storage bucket.
 * GET /api/incidents/photo.php?incident_id=123
 *
 * The database stores the Supabase object path in emergency_incidents.photo_path.
 * The service-role key is used only server-side and is never returned to clients.
 */

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Cache-Control: public, max-age=300');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET, OPTIONS');
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Use GET to retrieve an incident photo.']);
    exit;
}

$incidentId = filter_input(INPUT_GET, 'incident_id', FILTER_VALIDATE_INT);
if (!$incidentId || $incidentId < 1) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'A valid incident_id is required.']);
    exit;
}

try {
    require_once __DIR__ . '/../../../src/db_connect.php';
    $pdo = getDatabaseConnection();

    $stmt = $pdo->prepare(
        'SELECT photo_path FROM public.emergency_incidents WHERE incident_id = :incident_id LIMIT 1'
    );
    $stmt->execute([':incident_id' => $incidentId]);
    $photoPath = $stmt->fetchColumn();

    if (!is_string($photoPath) || trim($photoPath) === '') {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'No photo was attached to this incident.']);
        exit;
    }

    // Only accept the generated object path for this exact incident.
    $pattern = '/^incidents\/' . preg_quote((string)$incidentId, '/') . '\/[a-f0-9]{32}\.(jpg|png|webp|gif)$/';
    if (!preg_match($pattern, $photoPath)) {
        throw new RuntimeException('Stored incident photo object path is invalid.');
    }

    $supabaseUrl = rtrim(trim((string)(getenv('SUPABASE_URL') ?: '')), '/');
    $serviceRoleKey = trim((string)(getenv('SUPABASE_SERVICE_ROLE_KEY') ?: ''));
    $bucket = trim((string)(getenv('SUPABASE_STORAGE_BUCKET') ?: ''));

    if ($supabaseUrl === '' || $serviceRoleKey === '' || $bucket === '') {
        throw new RuntimeException('Supabase Storage configuration is incomplete.');
    }
    if (filter_var($supabaseUrl, FILTER_VALIDATE_URL) === false || stripos($supabaseUrl, 'https://') !== 0) {
        throw new RuntimeException('Supabase project URL is invalid.');
    }

    $encodedBucket = rawurlencode($bucket);
    $encodedPath = implode('/', array_map('rawurlencode', explode('/', $photoPath)));
    $objectUrl = $supabaseUrl . '/storage/v1/object/' . $encodedBucket . '/' . $encodedPath;

    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => implode("\r\n", [
                'apikey: ' . $serviceRoleKey,
                'Authorization: Bearer ' . $serviceRoleKey,
                'Accept: image/jpeg, image/png, image/webp, image/gif'
            ]),
            'timeout' => 25,
            'ignore_errors' => true
        ]
    ]);

    $imageBytes = @file_get_contents($objectUrl, false, $context);
    $upstreamHeaders = $http_response_header ?? [];
    $upstreamStatus = 0;

    foreach ($upstreamHeaders as $line) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $matches)) {
            $upstreamStatus = (int)$matches[1];
        }
    }

    if ($upstreamStatus === 404) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'The stored incident photo is unavailable in Supabase Storage.']);
        exit;
    }

    if ($imageBytes === false || $upstreamStatus < 200 || $upstreamStatus >= 300) {
        error_log('MDRRMO Supabase photo retrieval failed. HTTP ' . $upstreamStatus);
        throw new RuntimeException('Supabase Storage did not return the incident photo.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->buffer($imageBytes);
    $allowedMimeTypes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    if (!in_array($mime, $allowedMimeTypes, true)) {
        throw new RuntimeException('Stored incident photo has an unsupported image content type.');
    }

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string)strlen($imageBytes));
    header('Content-Disposition: inline; filename="incident-' . $incidentId . '"');
    echo $imageBytes;
    exit;
} catch (Throwable $e) {
    error_log('MDRRMO photo retrieval error: ' . get_class($e) . ': ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Unable to retrieve the incident photo.']);
    exit;
}

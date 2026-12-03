<?php
declare(strict_types=1);

/**
 * Stream a stored incident photo from PostgreSQL.
 * GET /api/incidents/photo.php?incident_id=123
 */

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Cache-Control: public, max-age=300');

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

    $storageReady = $pdo
        ->query("SELECT to_regclass('public.incident_photos') IS NOT NULL")
        ->fetchColumn();

    if (!$storageReady) {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'message' => 'Incident photo storage is not initialized. Apply migrations/001_create_incident_photos.sql to the Render PostgreSQL database.'
        ]);
        exit;
    }

    $stmt = $pdo->prepare(
        "SELECT mime_type, encode(photo_data, 'base64') AS photo_base64
           FROM public.incident_photos
          WHERE incident_id = :incident_id
          LIMIT 1"
    );
    $stmt->execute([':incident_id' => $incidentId]);
    $photo = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$photo || !isset($photo['photo_base64'])) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'No photo was found for this incident.']);
        exit;
    }

    $bytes = base64_decode((string)$photo['photo_base64'], true);
    if ($bytes === false) {
        throw new RuntimeException('Stored photo data could not be decoded.');
    }

    header('Content-Type: ' . $photo['mime_type']);
    header('Content-Length: ' . strlen($bytes));
    header('Content-Disposition: inline; filename="incident-' . $incidentId . '"');
    header('X-Content-Type-Options: nosniff');
    echo $bytes;
    exit;
} catch (Throwable $e) {
    error_log('MDRRMO photo retrieval error: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Unable to retrieve the incident photo.']);
    exit;
}

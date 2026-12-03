<?php
declare(strict_types=1);

/**
 * Stream an incident photo from the Render Persistent Disk.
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

    $stmt = $pdo->prepare(
        'SELECT photo_path FROM public.emergency_incidents WHERE incident_id = :incident_id LIMIT 1'
    );
    $stmt->execute([':incident_id' => $incidentId]);
    $photoPath = $stmt->fetchColumn();

    if (!is_string($photoPath) || $photoPath === '') {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'No photo was found for this incident.']);
        exit;
    }

    $storageDirectory = rtrim((string)(getenv('INCIDENT_PHOTO_STORAGE_DIR') ?: ''), DIRECTORY_SEPARATOR);
    if ($storageDirectory === '') {
        throw new RuntimeException('INCIDENT_PHOTO_STORAGE_DIR is not configured.');
    }

    // The database stores only a generated basename, never an arbitrary path.
    $safeFilename = basename($photoPath);
    if ($safeFilename !== $photoPath || !preg_match('/^incident-[0-9]+-[a-f0-9]{32}\\.(jpg|png|webp|gif)$/', $safeFilename)) {
        throw new RuntimeException('Stored incident photo path is invalid.');
    }

    $fullPath = $storageDirectory . DIRECTORY_SEPARATOR . $safeFilename;
    if (!is_file($fullPath) || !is_readable($fullPath)) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'The stored incident photo file is unavailable.']);
        exit;
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($fullPath);
    $allowedMimeTypes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    if (!in_array($mime, $allowedMimeTypes, true)) {
        throw new RuntimeException('Stored incident photo has an unsupported content type.');
    }

    $size = filesize($fullPath);
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string)$size);
    header('Content-Disposition: inline; filename="incident-' . $incidentId . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($fullPath);
    exit;
} catch (Throwable $e) {
    error_log('MDRRMO photo retrieval error: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Unable to retrieve the incident photo.']);
    exit;
}

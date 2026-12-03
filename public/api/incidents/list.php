<?php
declare(strict_types=1);

/**
 * MDRRMO incident list API.
 * GET /api/incidents/list.php?status=reported&type=Flood&limit=100
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function mdrrmoIncidentListResponse(int $statusCode, array $payload): never
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET, OPTIONS');
    mdrrmoIncidentListResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use GET to retrieve incident reports.'
    ]);
}

try {
    require_once __DIR__ . '/../../../src/db_connect.php';
    $pdo = getDatabaseConnection();

    // Keep existing incident listing available before the additive photo migration runs.
    $photoTableExists = $pdo
        ->query("SELECT to_regclass('public.incident_photos') IS NOT NULL")
        ->fetchColumn();

    if ($photoTableExists) {
        $photoSelect = ",
            CASE
                WHEN p.incident_id IS NULL THEN NULL
                ELSE 'https://mdrrmo-api-w643.onrender.com/api/incidents/photo.php?incident_id='
                     || i.incident_id::text
            END AS photo_url";
        $photoJoin = " LEFT JOIN public.incident_photos p ON p.incident_id = i.incident_id";
    } else {
        $photoSelect = ", NULL::text AS photo_url";
        $photoJoin = "";
    }

    $sql = "
        SELECT
            i.incident_id,
            i.emergency_type,
            i.description,
            i.persons_affected,
            i.latitude,
            i.longitude,
            i.gps_accuracy,
            i.status,
            i.reported_at
            $photoSelect
        FROM public.emergency_incidents i
        $photoJoin
        WHERE 1 = 1
    ";

    $params = [];

    if (isset($_GET['status']) && trim((string)$_GET['status']) !== '') {
        $sql .= ' AND LOWER(i.status) = LOWER(:status)';
        $params[':status'] = trim((string)$_GET['status']);
    }

    if (isset($_GET['type']) && trim((string)$_GET['type']) !== '') {
        $sql .= ' AND LOWER(i.emergency_type) = LOWER(:type)';
        $params[':type'] = trim((string)$_GET['type']);
    }

    $requestedLimit = filter_input(INPUT_GET, 'limit', FILTER_VALIDATE_INT);
    if ($requestedLimit === false || $requestedLimit === null) {
        $requestedLimit = 100;
    }
    $limit = max(1, min(500, $requestedLimit));
    $sql .= ' ORDER BY i.reported_at DESC NULLS LAST, i.incident_id DESC LIMIT ' . $limit;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($incidents as &$incident) {
        $incident['incident_id'] = (int)$incident['incident_id'];
        if (isset($incident['persons_affected']) && is_numeric($incident['persons_affected'])) {
            $incident['persons_affected'] = (int)$incident['persons_affected'];
        }
        foreach (['latitude', 'longitude', 'gps_accuracy'] as $field) {
            if (isset($incident[$field]) && is_numeric($incident[$field])) {
                $incident[$field] = (float)$incident[$field];
            }
        }
    }
    unset($incident);

    mdrrmoIncidentListResponse(200, [
        'success' => true,
        'message' => 'Emergency reports retrieved successfully.',
        'count' => count($incidents),
        'data' => $incidents
    ]);
} catch (Throwable $e) {
    error_log('MDRRMO incident list API error: ' . $e->getMessage());
    mdrrmoIncidentListResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check the Render server logs.'
    ]);
}

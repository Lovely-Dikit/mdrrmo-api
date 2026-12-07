<?php
declare(strict_types=1);

/**
 * Authenticated MDRRMO Command Center status transition.
 * POST /api/incidents/update-status.php
 * JSON: {"incident_id": 123, "status": "ACCEPTED"|"RESOLVED"}
 *
 * Only the Command Center server-side proxy may call this endpoint.
 * COMMAND_CENTER_STATUS_TOKEN is configured in Render and never sent to browsers.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$allowedOrigins = ['https://mdrrmo-command-fxyl.hatchable.site'];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 600');

function statusResponse(int $code, array $payload): never {
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST, OPTIONS');
    statusResponse(405, ['success' => false, 'error' => 'Method not allowed. Use POST.']);
}

$expectedToken = trim((string)(getenv('COMMAND_CENTER_STATUS_TOKEN') ?: ''));
$authorization = trim((string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
if ($expectedToken === '' || !preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)
    || !hash_equals($expectedToken, trim($matches[1]))) {
    statusResponse(401, ['success' => false, 'error' => 'Unauthorized Command Center request.']);
}

$contentType = strtolower(trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
if ($contentType !== 'application/json') {
    statusResponse(415, ['success' => false, 'error' => 'Content-Type must be application/json.']);
}
$body = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($body)) {
    statusResponse(400, ['success' => false, 'error' => 'A valid JSON request body is required.']);
}
$rawId = $body['incident_id'] ?? null;
if (!(is_int($rawId) || (is_string($rawId) && preg_match('/^[1-9][0-9]*$/', $rawId)))) {
    statusResponse(400, ['success' => false, 'error' => 'A positive incident_id is required.']);
}
$incidentId = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($incidentId === false) {
    statusResponse(400, ['success' => false, 'error' => 'incident_id is outside the supported range.']);
}
$requestedStatus = strtoupper(trim((string)($body['status'] ?? '')));
if (!in_array($requestedStatus, ['ACCEPTED', 'RESOLVED'], true)) {
    statusResponse(400, ['success' => false, 'error' => 'status must be ACCEPTED or RESOLVED.']);
}

try {
    require_once __DIR__ . '/../../../src/db_connect.php';
    $pdo = getDatabaseConnection();

    // Conditional update enforces the workflow atomically and prevents duplicate transitions.
    $expectedCurrent = $requestedStatus === 'ACCEPTED' ? 'reported' : 'accepted';
    $stmt = $pdo->prepare(
        'UPDATE public.emergency_incidents
            SET status = :new_status, updated_at = CURRENT_TIMESTAMP
          WHERE incident_id = :incident_id
            AND LOWER(status) = :expected_status
        RETURNING incident_id, emergency_type, description, persons_affected,
                  latitude, longitude, gps_accuracy, status, reported_at,
                  updated_at, photo_path,
                  CASE WHEN photo_path IS NULL OR photo_path = '' THEN NULL
                       ELSE ''https://mdrrmo-api-w643.onrender.com/api/incidents/photo.php?incident_id='' || incident_id::text
                  END AS photo_url'
    );
    $stmt->execute([
        ':new_status' => strtolower($requestedStatus),
        ':incident_id' => $incidentId,
        ':expected_status' => $expectedCurrent
    ]);
    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        $check = $pdo->prepare('SELECT status FROM public.emergency_incidents WHERE incident_id = :incident_id');
        $check->execute([':incident_id' => $incidentId]);
        $current = $check->fetchColumn();
        if ($current === false) {
            statusResponse(404, ['success' => false, 'error' => 'Incident not found.']);
        }
        statusResponse(409, [
            'success' => false,
            'error' => 'Invalid or duplicate status transition.',
            'current_status' => strtoupper((string)$current),
            'requested_status' => $requestedStatus
        ]);
    }

    $incident['incident_id'] = (int)$incident['incident_id'];
    $incident['persons_affected'] = (int)$incident['persons_affected'];
    foreach (['latitude', 'longitude', 'gps_accuracy'] as $field) {
        if ($incident[$field] !== null) $incident[$field] = (float)$incident[$field];
    }
    statusResponse(200, [
        'success' => true,
        'message' => 'Incident status updated successfully.',
        'data' => $incident
    ]);
} catch (Throwable $e) {
    error_log('MDRRMO status update error: ' . get_class($e) . ': ' . $e->getMessage());
    statusResponse(500, ['success' => false, 'error' => 'Unable to update incident status. Check the Render server logs.']);
}

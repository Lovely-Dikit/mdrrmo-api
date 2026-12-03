<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * Endpoint: POST /api/incidents/create.php
 *
 * Features:
 * - CORS support for Hatchable website
 * - OPTIONS preflight handling
 * - JSON and FormData support
 * - GPS coordinate validation
 * - Optional photo validation
 * - PostgreSQL database insertion
 * - PostGIS geometry generation
 */

header('Content-Type: application/json; charset=utf-8');

/*
|--------------------------------------------------------------------------
| CORS CONFIGURATION
|--------------------------------------------------------------------------
*/

$allowedOrigins = [
    'https://mdrrmo-constituents-zlnw.hatchable.site'
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if (in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}

header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Access-Control-Max-Age: 86400');

/*
|--------------------------------------------------------------------------
| JSON RESPONSE FUNCTION
|--------------------------------------------------------------------------
*/

function respond(int $status, array $data): never
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    exit;
}

/*
|--------------------------------------------------------------------------
| HANDLE CORS PREFLIGHT
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/*
|--------------------------------------------------------------------------
| ALLOW POST ONLY
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    header('Allow: POST, OPTIONS');

    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ]);
}

/*
|--------------------------------------------------------------------------
| MAIN PROCESS
|--------------------------------------------------------------------------
*/

try {

    /*
    |--------------------------------------------------------------------------
    | DATABASE CONNECTION
    |--------------------------------------------------------------------------
    */

    require_once __DIR__ . '/../../../src/db_connect.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection helper was not loaded.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | READ JSON OR FORMDATA
    |--------------------------------------------------------------------------
    */

    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';

    if (stripos($contentType, 'application/json') !== false) {

        $rawInput = file_get_contents('php://input');

        $data = json_decode($rawInput ?: '', true);

        if (
            !is_array($data) ||
            json_last_error() !== JSON_ERROR_NONE
        ) {
            respond(400, [
                'success' => false,
                'message' => 'Invalid JSON request.'
            ]);
        }

    } else {

        $data = $_POST;
    }

    /*
    |--------------------------------------------------------------------------
    | READ FORM VALUES
    |--------------------------------------------------------------------------
    */

    $emergencyType = trim(
        (string)($data['emergency_type'] ?? '')
    );

    $description = trim(
        (string)($data['description'] ?? '')
    );

    $personsRaw = $data['persons_affected'] ?? null;

    $latitudeRaw = $data['latitude'] ?? null;

    $longitudeRaw = $data['longitude'] ?? null;

    $accuracyRaw = $data['gps_accuracy'] ?? null;

    /*
    |--------------------------------------------------------------------------
    | VALIDATE EMERGENCY TYPE
    |--------------------------------------------------------------------------
    */

    $allowedTypes = [
        'Flood',
        'Fire',
        'Landslide',
        'Road Accident',
        'Medical Emergency',
        'Storm/Typhoon',
        'Typhoon / Severe Weather',
        'Earthquake',
        'Other'
    ];

    if (!in_array($emergencyType, $allowedTypes, true)) {

        respond(422, [
            'success' => false,
            'message' => 'Please select a valid emergency type.'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | VALIDATE DESCRIPTION
    |--------------------------------------------------------------------------
    */

    if ($description === '') {

        respond(422, [
            'success' => false,
            'message' => 'Please describe the emergency.'
        ]);
    }

    if (strlen($description) > 5000) {

        respond(422, [
            'success' => false,
            'message' => 'Description must not exceed 5000 characters.'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | VALIDATE PERSONS AFFECTED
    |--------------------------------------------------------------------------
    */

    if (
        $personsRaw === null ||
        filter_var($personsRaw, FILTER_VALIDATE_INT) === false ||
        (int)$personsRaw < 0
    ) {

        respond(422, [
            'success' => false,
            'message' => 'Enter a valid number of persons affected.'
        ]);
    }

    $personsAffected = (int)$personsRaw;

    /*
    |--------------------------------------------------------------------------
    | VALIDATE GPS COORDINATES
    |--------------------------------------------------------------------------
    */

    if (
        !is_numeric($latitudeRaw) ||
        !is_numeric($longitudeRaw)
    ) {

        respond(422, [
            'success' => false,
            'message' => 'Valid GPS latitude and longitude are required.'
        ]);
    }

    $latitude = (float)$latitudeRaw;

    $longitude = (float)$longitudeRaw;

    if (
        $latitude < -90 ||
        $latitude > 90 ||
        $longitude < -180 ||
        $longitude > 180
    ) {

        respond(422, [
            'success' => false,
            'message' => 'GPS coordinates are outside the valid range.'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | VALIDATE GPS ACCURACY
    |--------------------------------------------------------------------------
    */

    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {

        if (
            !is_numeric($accuracyRaw) ||
            (float)$accuracyRaw < 0
        ) {

            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a non-negative number.'
            ]);
        }

        $accuracy = (float)$accuracyRaw;
    }

    /*
    |--------------------------------------------------------------------------
    | OPTIONAL PHOTO VALIDATION AND SAFE BUFFERING
    |--------------------------------------------------------------------------
    | Only JPEG, PNG, WEBP and GIF are accepted (maximum 5 MiB).
    | PHP's upload temp file is read only as an upload buffer; durable storage
    | is PostgreSQL BYTEA, written after the incident row receives its ID.
    |--------------------------------------------------------------------------
    */

    $photoUpload = null;

    if (
        isset($_FILES['photo']) &&
        (int)($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
    ) {
        $uploadedPhoto = $_FILES['photo'];

        if ((int)($uploadedPhoto['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            respond(422, [
                'success' => false,
                'message' => 'Photo upload failed. Please try again.'
            ]);
        }

        $temporaryPath = (string)($uploadedPhoto['tmp_name'] ?? '');

        if ($temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
            respond(422, [
                'success' => false,
                'message' => 'The uploaded photo could not be verified.'
            ]);
        }

        $photoSize = (int)($uploadedPhoto['size'] ?? 0);

        if ($photoSize < 1 || $photoSize > 5 * 1024 * 1024) {
            respond(422, [
                'success' => false,
                'message' => 'Photo must be greater than 0 bytes and must not exceed 5 MB.'
            ]);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($temporaryPath);

        $mimeExtensions = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif'
        ];

        if (!isset($mimeExtensions[$mime])) {
            respond(422, [
                'success' => false,
                'message' => 'Only JPEG, PNG, WEBP and GIF images are allowed.'
            ]);
        }

        $photoBytes = file_get_contents($temporaryPath);

        if ($photoBytes === false || strlen($photoBytes) !== $photoSize) {
            respond(422, [
                'success' => false,
                'message' => 'The uploaded photo could not be read completely.'
            ]);
        }

        $originalFilename = basename((string)($uploadedPhoto['name'] ?? 'incident-photo'));
        $originalFilename = preg_replace('/[\\x00-\\x1F\\x7F]/u', '', $originalFilename) ?: 'incident-photo';

        $photoUpload = [
            'bytes' => $photoBytes,
            'mime_type' => $mime,
            'extension' => $mimeExtensions[$mime],
            'original_filename' => mb_substr($originalFilename, 0, 255),
            'file_size' => $photoSize
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | CONNECT TO POSTGRESQL
    |--------------------------------------------------------------------------
    */

    $pdo = getDatabaseConnection();

    /*
    |--------------------------------------------------------------------------
    | INSERT INCIDENT AND OPTIONAL PHOTO ATOMICALLY
    |--------------------------------------------------------------------------
    */

    $pdo->beginTransaction();

    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            description,
            persons_affected,
            status,
            reported_at,
            updated_at
        )
        VALUES (
            :emergency_type,
            :latitude,
            :longitude,
            :gps_accuracy,
            ST_SetSRID(
                ST_MakePoint(:geom_longitude, :geom_latitude),
                4326
            ),
            :description,
            :persons_affected,
            'reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP
        )
        RETURNING incident_id, reported_at
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':emergency_type' => $emergencyType,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':gps_accuracy' => $accuracy,
        ':geom_longitude' => $longitude,
        ':geom_latitude' => $latitude,
        ':description' => $description,
        ':persons_affected' => $personsAffected
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException('Database did not return the incident record.');
    }

    $incidentId = (int)$incident['incident_id'];
    $photoUrl = null;
    $photoPath = null;

    if ($photoUpload !== null) {
        $photoTableExists = $pdo
            ->query("SELECT to_regclass('public.incident_photos') IS NOT NULL")
            ->fetchColumn();

        if (!$photoTableExists) {
            throw new RuntimeException(
                'Photo storage is not initialized. Apply migrations/001_create_incident_photos.sql before accepting photo uploads.'
            );
        }

        // Random 128-bit suffix plus a database UNIQUE constraint prevents collisions.
        $photoPath = sprintf(
            'incident-%d-%s.%s',
            $incidentId,
            bin2hex(random_bytes(16)),
            $photoUpload['extension']
        );

        $photoInsert = $pdo->prepare("
            INSERT INTO public.incident_photos (
                incident_id,
                storage_key,
                mime_type,
                original_filename,
                file_size,
                photo_data,
                created_at
            )
            VALUES (
                :incident_id,
                :storage_key,
                :mime_type,
                :original_filename,
                :file_size,
                decode(:photo_base64, 'base64'),
                CURRENT_TIMESTAMP
            )
        ");

        $photoInsert->execute([
            ':incident_id' => $incidentId,
            ':storage_key' => $photoPath,
            ':mime_type' => $photoUpload['mime_type'],
            ':original_filename' => $photoUpload['original_filename'],
            ':file_size' => $photoUpload['file_size'],
            ':photo_base64' => base64_encode($photoUpload['bytes'])
        ]);

        $photoUrl = 'https://mdrrmo-api-w643.onrender.com/api/incidents/photo.php?incident_id='
            . rawurlencode((string)$incidentId);
    }

    $pdo->commit();

    /*
    |--------------------------------------------------------------------------
    | SUCCESS RESPONSE
    |--------------------------------------------------------------------------
    */

    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => $incidentId,
        'reported_at' => $incident['reported_at'],
        'photo_url' => $photoUrl,
        'photo_path' => $photoPath
    ]);

} catch (Throwable $e) {

    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    /*
    |--------------------------------------------------------------------------
    | ERROR LOGGING
    |--------------------------------------------------------------------------
    */

    error_log(
        'MDRRMO API ERROR: ' .
        get_class($e) . ': ' .
        $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to save emergency report. Please check the Render server logs.'
    ]);
}

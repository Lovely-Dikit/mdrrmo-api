
<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * POST /api/incidents/create.php
 *
 * Features:
 * - CORS support for Hatchable website
 * - OPTIONS preflight handling
 * - JSON and FormData requests
 * - GPS coordinate validation
 * - PostgreSQL incident insertion
 * - PostGIS geometry generation
 * - Actual image storage using PostgreSQL BYTEA
 * - Photo metadata storage
 * - Photo retrieval path generation
 */

// =====================================================
// 1. CORS CONFIGURATION
// =====================================================

$allowedOrigins = [
    'https://mdrrmo-constituents-zlnw.hatchable.site'
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($origin !== '') {
    if (!in_array($origin, $allowedOrigins, true)) {
        http_response_code(403);
        exit;
    }

    header('Access-Control-Allow-Origin: ' . $origin);
}

header('Vary: Origin');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept');
header('Access-Control-Max-Age: 86400');
header('X-Content-Type-Options: nosniff');
header('Content-Type: application/json; charset=utf-8');

// =====================================================
// 2. HANDLE CORS PREFLIGHT
// IMPORTANT: Must happen before database connection.
// =====================================================

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// =====================================================
// 3. JSON RESPONSE FUNCTION
// =====================================================

function respond(int $status, array $data): never
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    exit;
}

// =====================================================
// 4. VALIDATE REQUEST METHOD
// =====================================================

if ($method !== 'POST') {
    header('Allow: POST, OPTIONS');

    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ]);
}

// =====================================================
// 5. DATABASE CONNECTION
// =====================================================

$pdo = null;

try {

    require_once dirname(__DIR__, 3) . '/src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection helper not found.'
        );
    }

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Invalid PostgreSQL database connection.'
        );
    }

    $pdo->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    // =================================================
    // 6. READ REQUEST DATA
    // =================================================

    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';

    if (stripos($contentType, 'application/json') !== false) {

        $rawInput = file_get_contents('php://input');

        $data = json_decode($rawInput ?: '', true);

        if (!is_array($data) || json_last_error() !== JSON_ERROR_NONE) {
            respond(400, [
                'success' => false,
                'message' => 'Invalid JSON request.'
            ]);
        }

    } else {

        // FormData / multipart form submission
        $data = $_POST;

    }

    // =================================================
    // 7. EXTRACT FORM VALUES
    // =================================================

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

    // =================================================
    // 8. VALIDATE EMERGENCY TYPE
    // =================================================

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

    // =================================================
    // 9. VALIDATE DESCRIPTION
    // =================================================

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

    // =================================================
    // 10. VALIDATE PERSONS AFFECTED
    // =================================================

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

    // =================================================
    // 11. VALIDATE GPS COORDINATES
    // =================================================

    if (
        !is_numeric($latitudeRaw) ||
        !is_numeric($longitudeRaw)
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Valid GPS coordinates are required.'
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

    // =================================================
    // 12. VALIDATE GPS ACCURACY
    // =================================================

    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {

        if (
            !is_numeric($accuracyRaw) ||
            (float)$accuracyRaw < 0
        ) {
            respond(422, [
                'success' => false,
                'message' => 'Invalid GPS accuracy value.'
            ]);
        }

        $accuracy = (float)$accuracyRaw;
    }

    // =================================================
    // 13. PROCESS OPTIONAL PHOTO
    // =================================================

    $photoBytes = null;
    $photoMime = null;
    $photoFilename = null;
    $photoBase64 = null;

    if (
        isset($_FILES['photo']) &&
        is_array($_FILES['photo']) &&
        $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE
    ) {

        $photo = $_FILES['photo'];

        if ($photo['error'] !== UPLOAD_ERR_OK) {

            $uploadMessages = [
                UPLOAD_ERR_INI_SIZE =>
                    'Photo exceeds the server upload limit.',

                UPLOAD_ERR_FORM_SIZE =>
                    'Photo exceeds the allowed form size.',

                UPLOAD_ERR_PARTIAL =>
                    'Photo upload was incomplete.',

                UPLOAD_ERR_NO_TMP_DIR =>
                    'Server temporary upload directory is missing.',

                UPLOAD_ERR_CANT_WRITE =>
                    'Server could not write the uploaded photo.',

                UPLOAD_ERR_EXTENSION =>
                    'Photo upload was blocked by a PHP extension.'
            ];

            respond(422, [
                'success' => false,
                'message' => $uploadMessages[$photo['error']]
                    ?? 'Photo upload failed.'
            ]);
        }

        // Maximum photo size: 5 MB

        if ($photo['size'] > 5 * 1024 * 1024) {
            respond(422, [
                'success' => false,
                'message' => 'Photo must not exceed 5 MB.'
            ]);
        }

        if (
            !is_uploaded_file($photo['tmp_name']) ||
            !is_file($photo['tmp_name'])
        ) {
            respond(422, [
                'success' => false,
                'message' => 'Invalid uploaded photo.'
            ]);
        }

        // Detect actual MIME type

        $finfo = new finfo(FILEINFO_MIME_TYPE);

        $photoMime = $finfo->file($photo['tmp_name']);

        $allowedMimes = [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif'
        ];

        if (!in_array($photoMime, $allowedMimes, true)) {
            respond(422, [
                'success' => false,
                'message' => 'Only JPEG, PNG, WEBP, and GIF images are allowed.'
            ]);
        }

        // Verify that the uploaded file is a readable image

        if (@getimagesize($photo['tmp_name']) === false) {
            respond(422, [
                'success' => false,
                'message' => 'The uploaded file is not a valid image.'
            ]);
        }

        // Read actual binary image data

        $photoBytes = file_get_contents($photo['tmp_name']);

        if ($photoBytes === false || $photoBytes === '') {
            respond(422, [
                'success' => false,
                'message' => 'Unable to read uploaded photo.'
            ]);
        }

        // Convert binary image to Base64.
        // PostgreSQL will convert it back to BYTEA using decode().

        $photoBase64 = base64_encode($photoBytes);

        // Sanitize filename

        $photoFilename = basename(
            str_replace('\\', '/', (string)$photo['name'])
        );

        $photoFilename = preg_replace(
            '/[\x00-\x1F\x7F]/',
            '',
            $photoFilename
        );

        $photoFilename = substr(
            $photoFilename,
            0,
            255
        );
    }

    // =================================================
    // 14. INSERT INCIDENT INTO POSTGRESQL
    // =================================================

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

            photo_data,
            photo_mime,
            photo_filename,
            photo_path,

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
                ST_MakePoint(
                    :geom_longitude,
                    :geom_latitude
                ),
                4326
            ),

            :description,
            :persons_affected,

            decode(:photo_data_base64, 'base64'),
            :photo_mime,
            :photo_filename,
            NULL,

            'reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP

        )

        RETURNING incident_id, reported_at
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->bindValue(
        ':emergency_type',
        $emergencyType,
        PDO::PARAM_STR
    );

    $stmt->bindValue(
        ':latitude',
        $latitude
    );

    $stmt->bindValue(
        ':longitude',
        $longitude
    );

    $stmt->bindValue(
        ':gps_accuracy',
        $accuracy,
        $accuracy === null ? PDO::PARAM_NULL : PDO::PARAM_STR
    );

    $stmt->bindValue(
        ':geom_longitude',
        $longitude
    );

    $stmt->bindValue(
        ':geom_latitude',
        $latitude
    );

    $stmt->bindValue(
        ':description',
        $description,
        PDO::PARAM_STR
    );

    $stmt->bindValue(
        ':persons_affected',
        $personsAffected,
        PDO::PARAM_INT
    );

    $stmt->bindValue(
        ':photo_data_base64',
        $photoBase64,
        $photoBase64 === null ? PDO::PARAM_NULL : PDO::PARAM_STR
    );

    $stmt->bindValue(
        ':photo_mime',
        $photoMime,
        $photoMime === null ? PDO::PARAM_NULL : PDO::PARAM_STR
    );

    $stmt->bindValue(
        ':photo_filename',
        $photoFilename,
        $photoFilename === null ? PDO::PARAM_NULL : PDO::PARAM_STR
    );

    $stmt->execute();

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'Database did not return the incident record.'
        );
    }

    $incidentId = (int)$incident['incident_id'];

    // =================================================
    // 15. SAVE PHOTO RETRIEVAL PATH
    // =================================================

    $photoPath = null;

    if ($photoBytes !== null) {

        $photoPath = '/api/incidents/photo.php?id=' . $incidentId;

        $update = $pdo->prepare("
            UPDATE public.emergency_incidents
            SET photo_path = :photo_path
            WHERE incident_id = :incident_id
        ");

        $update->execute([
            ':photo_path' => $photoPath,
            ':incident_id' => $incidentId
        ]);
    }

    // =================================================
    // 16. COMMIT TRANSACTION
    // =================================================

    $pdo->commit();

    // =================================================
    // 17. SUCCESS RESPONSE
    // =================================================

    respond(201, [
        'success' => true,

        'message' => 'Emergency report submitted successfully.',

        'incident_id' => $incidentId,

        'reported_at' => $incident['reported_at'],

        'emergency_type' => $emergencyType,

        'persons_affected' => $personsAffected,

        'latitude' => $latitude,

        'longitude' => $longitude,

        'photo_uploaded' => $photoBytes !== null,

        'photo_filename' => $photoFilename,

        'photo_mime' => $photoMime,

        'photo_path' => $photoPath
    ]);

} catch (Throwable $e) {

    // =================================================
    // 18. ERROR HANDLING
    // =================================================

    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'MDRRMO API ERROR: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to save emergency report. Please check the server logs.'
    ]);
}

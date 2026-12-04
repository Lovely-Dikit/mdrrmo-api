<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * POST /api/incidents/create.php
 *
 * Required Render environment variables:
 * SUPABASE_URL
 * SUPABASE_SERVICE_ROLE_KEY
 * SUPABASE_STORAGE_BUCKET=incident-photos
 *
 * The service-role key is server-side only. Never expose it in site.js.
 */

header('Content-Type: application/json; charset=utf-8');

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

function respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Supabase Storage REST request using PHP streams (no cURL extension needed).
 */
function supabaseStorageRequest(
    string $method,
    string $url,
    string $serviceRoleKey,
    ?string $body = null,
    ?string $contentType = null
): array {
    $headers = [
        'apikey: ' . $serviceRoleKey,
        'Authorization: Bearer ' . $serviceRoleKey,
        'Accept: application/json'
    ];

    if ($contentType !== null) {
        $headers[] = 'Content-Type: ' . $contentType;
    }
    if ($method === 'POST') {
        $headers[] = 'x-upsert: false';
    }

    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $body ?? '',
            'timeout' => 30,
            'ignore_errors' => true
        ]
    ]);

    $responseBody = @file_get_contents($url, false, $context);
    $responseHeaders = $http_response_header ?? [];
    $statusCode = 0;

    foreach ($responseHeaders as $responseHeader) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $responseHeader, $matches)) {
            $statusCode = (int)$matches[1];
        }
    }

    return [
        'status' => $statusCode,
        'body' => $responseBody === false ? '' : $responseBody
    ];
}

function supabaseObjectUrl(
    string $supabaseUrl,
    string $bucket,
    string $objectPath
): string {
    $encodedBucket = rawurlencode($bucket);
    $encodedPath = implode('/', array_map('rawurlencode', explode('/', $objectPath)));

    return rtrim($supabaseUrl, '/') .
        '/storage/v1/object/' . $encodedBucket . '/' . $encodedPath;
}

/**
 * Retrieve the authoritative 37-barangay Malitbog boundary dataset.
 * Fail closed: if the boundary service is unavailable, do not accept a report
 * whose municipality cannot be verified server-side.
 */
function fetchMalitbogBoundaryFeatures(): array
{
    $url = 'https://mdrrmo-api-w643.onrender.com/gis/malitbog_barangays.geojson';
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => "Accept: application/geo+json, application/json\r\n",
            'timeout' => 10,
            'ignore_errors' => true
        ]
    ]);

    $body = @file_get_contents($url, false, $context);
    $statusCode = 0;
    foreach (($http_response_header ?? []) as $line) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $matches)) {
            $statusCode = (int)$matches[1];
        }
    }

    if ($body === false || $statusCode < 200 || $statusCode >= 300) {
        throw new RuntimeException('Malitbog barangay boundary service is unavailable.');
    }

    $geojson = json_decode($body, true);
    $features = $geojson['features'] ?? null;
    if (
        !is_array($geojson) ||
        ($geojson['type'] ?? null) !== 'FeatureCollection' ||
        !is_array($features) ||
        count($features) !== 37
    ) {
        throw new RuntimeException('The Malitbog boundary dataset is incomplete or invalid.');
    }

    $names = [];
    foreach ($features as $feature) {
        $properties = $feature['properties'] ?? [];
        $geometry = $feature['geometry'] ?? [];
        $name = trim((string)($properties['NAME_3'] ?? ''));

        if (
            ($properties['NAME_2'] ?? null) !== 'Malitbog' ||
            ($properties['NAME_1'] ?? null) !== 'Southern Leyte' ||
            ($properties['NAME_0'] ?? null) !== 'Philippines' ||
            $name === '' ||
            isset($names[$name]) ||
            !in_array($geometry['type'] ?? '', ['Polygon', 'MultiPolygon'], true)
        ) {
            throw new RuntimeException('The Malitbog boundary dataset failed feature validation.');
        }
        $names[$name] = true;
    }

    if (count($names) !== 37) {
        throw new RuntimeException('The Malitbog boundary dataset does not contain 37 unique barangays.');
    }

    return $features;
}

function pointOnBoundarySegment(float $x, float $y, array $a, array $b): bool
{
    if (!isset($a[0], $a[1], $b[0], $b[1])) return false;

    $ax = (float)$a[0];
    $ay = (float)$a[1];
    $dx = (float)$b[0] - $ax;
    $dy = (float)$b[1] - $ay;
    $lengthSquared = ($dx * $dx) + ($dy * $dy);
    $tolerance = 1.0e-10;

    // GeoJSON rings repeat their first coordinate at the end. Ignore that
    // zero-length closing segment except when the point is that exact vertex.
    if ($lengthSquared <= 1.0e-20) {
        return abs($x - $ax) <= $tolerance && abs($y - $ay) <= $tolerance;
    }

    $cross = ($x - $ax) * $dy - ($y - $ay) * $dx;
    if (abs($cross) > $tolerance) return false;

    $dot = ($x - $ax) * $dx + ($y - $ay) * $dy;
    return $dot >= -$tolerance && $dot <= $lengthSquared + $tolerance;
}

function pointInBoundaryRing(float $x, float $y, array $ring): bool
{
    if (count($ring) < 4) return false;

    $inside = false;
    $count = count($ring);
    for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
        $a = $ring[$i];
        $b = $ring[$j];
        if (!is_array($a) || !is_array($b) || !isset($a[0], $a[1], $b[0], $b[1])) {
            continue;
        }

        if (pointOnBoundarySegment($x, $y, $a, $b)) return true;

        $ay = (float)$a[1];
        $by = (float)$b[1];
        if (($ay > $y) !== ($by > $y)) {
            $intersectionX = (((float)$b[0] - (float)$a[0]) * ($y - $ay) / ($by - $ay))
                + (float)$a[0];
            if ($x < $intersectionX) $inside = !$inside;
        }
    }

    return $inside;
}

function pointInBoundaryPolygon(float $x, float $y, array $rings): bool
{
    if (!$rings || !is_array($rings[0]) || !pointInBoundaryRing($x, $y, $rings[0])) {
        return false;
    }

    foreach (array_slice($rings, 1) as $hole) {
        if (is_array($hole) && pointInBoundaryRing($x, $y, $hole)) return false;
    }

    return true;
}

function pointInMalitbogGeometry(float $longitude, float $latitude, array $geometry): bool
{
    $type = $geometry['type'] ?? '';
    $coordinates = $geometry['coordinates'] ?? null;

    if ($type === 'Polygon' && is_array($coordinates)) {
        return pointInBoundaryPolygon($longitude, $latitude, $coordinates);
    }

    if ($type === 'MultiPolygon' && is_array($coordinates)) {
        foreach ($coordinates as $polygon) {
            if (is_array($polygon) && pointInBoundaryPolygon($longitude, $latitude, $polygon)) {
                return true;
            }
        }
    }

    return false;
}

function countMalitbogBarangayMatches(float $latitude, float $longitude): int
{
    $matches = 0;
    foreach (fetchMalitbogBoundaryFeatures() as $feature) {
        if (pointInMalitbogGeometry($longitude, $latitude, $feature['geometry'] ?? [])) {
            $matches++;
        }
    }
    return $matches;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');
    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ]);
}

$pdo = null;
$uploadedStorageObjectPath = null;
$supabaseUrl = null;
$supabaseServiceRoleKey = null;
$supabaseBucket = null;

try {
    /*
    |--------------------------------------------------------------------------
    | DATABASE CONNECTION
    |--------------------------------------------------------------------------
    */
    require_once __DIR__ . '/../../../src/db_connect.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException('Database connection helper was not loaded.');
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

        if (!is_array($data) || json_last_error() !== JSON_ERROR_NONE) {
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
    | READ AND VALIDATE REPORT FIELDS
    |--------------------------------------------------------------------------
    */
    $emergencyType = trim((string)($data['emergency_type'] ?? ''));
    $description = trim((string)($data['description'] ?? ''));
    $personsRaw = $data['persons_affected'] ?? null;
    $latitudeRaw = $data['latitude'] ?? null;
    $longitudeRaw = $data['longitude'] ?? null;
    $accuracyRaw = $data['gps_accuracy'] ?? null;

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

    if (!is_numeric($latitudeRaw) || !is_numeric($longitudeRaw)) {
        respond(422, [
            'success' => false,
            'message' => 'Valid GPS latitude and longitude are required.'
        ]);
    }

    $latitude = (float)$latitudeRaw;
    $longitude = (float)$longitudeRaw;

    if (
        $latitude < -90 || $latitude > 90 ||
        $longitude < -180 || $longitude > 180
    ) {
        respond(422, [
            'success' => false,
            'message' => 'GPS coordinates are outside the valid range.'
        ]);
    }

    try {
        $barangayMatches = countMalitbogBarangayMatches($latitude, $longitude);
    } catch (Throwable $boundaryError) {
        error_log('MDRRMO boundary validation unavailable: ' . $boundaryError->getMessage());
        respond(503, [
            'success' => false,
            'message' => 'Malitbog barangay boundaries could not be verified. Please try again shortly.'
        ]);
    }

    if ($barangayMatches === 0) {
        respond(422, [
            'success' => false,
            'message' => 'The actual incident pin must be inside one of Malitbog\'s 37 official barangays.'
        ]);
    }

    if ($barangayMatches > 1) {
        respond(422, [
            'success' => false,
            'message' => 'The incident pin is on an unclear barangay boundary. Move it slightly inside the correct barangay.'
        ]);
    }

    $accuracy = null;
    if ($accuracyRaw !== null && $accuracyRaw !== '') {
        if (!is_numeric($accuracyRaw) || (float)$accuracyRaw < 0) {
            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a non-negative number.'
            ]);
        }
        $accuracy = (float)$accuracyRaw;
    }

    /*
    |--------------------------------------------------------------------------
    | VALIDATE OPTIONAL PHOTO
    |--------------------------------------------------------------------------
    | The frontend must send the file using FormData key "photo".
    | Accepted MIME types: JPEG, PNG, WEBP. Maximum: 5 MiB.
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
                'message' => 'Only JPEG, PNG, WEBP, and GIF images are allowed.'
            ]);
        }

        $photoBytes = file_get_contents($temporaryPath);
        if ($photoBytes === false || strlen($photoBytes) !== $photoSize) {
            respond(422, [
                'success' => false,
                'message' => 'The uploaded photo could not be read completely.'
            ]);
        }

        $photoUpload = [
            'bytes' => $photoBytes,
            'mime_type' => $mime,
            'extension' => $mimeExtensions[$mime]
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | READ SUPABASE SETTINGS FROM RENDER
    |--------------------------------------------------------------------------
    */
    $photoStorageError = null;

    if ($photoUpload !== null) {
        $supabaseUrl = rtrim(trim((string)(getenv('SUPABASE_URL') ?: '')), '/');
        $supabaseServiceRoleKey = trim(
            (string)(getenv('SUPABASE_SERVICE_ROLE_KEY') ?: '')
        );
        $supabaseBucket = trim(
            (string)(getenv('SUPABASE_STORAGE_BUCKET') ?: '')
        );

        if (
            $supabaseUrl === '' ||
            $supabaseServiceRoleKey === '' ||
            $supabaseBucket === ''
        ) {
            $photoStorageError = 'Supabase Storage is not fully configured on the server.';
        } elseif (
            filter_var($supabaseUrl, FILTER_VALIDATE_URL) === false ||
            stripos($supabaseUrl, 'https://') !== 0
        ) {
            $photoStorageError = 'The Supabase project URL is invalid.';
        }
    }

    /*
    |--------------------------------------------------------------------------
    | CONNECT TO POSTGRESQL
    |--------------------------------------------------------------------------
    */
    $pdo = getDatabaseConnection();

    /*
    |--------------------------------------------------------------------------
    | INSERT INCIDENT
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
    $photoPath = null;
    $photoUploaded = false;

    /*
    |--------------------------------------------------------------------------
    | UPLOAD PHOTO TO SUPABASE STORAGE
    |--------------------------------------------------------------------------
    | If Storage upload fails, preserve the emergency report and return a
    | photo warning to the frontend. Do not write a fake/local photo_path.
    |--------------------------------------------------------------------------
    */
    if ($photoUpload !== null && $photoStorageError === null) {
        $photoPath = sprintf(
            'incidents/%d/%s.%s',
            $incidentId,
            bin2hex(random_bytes(16)),
            $photoUpload['extension']
        );

        $objectUrl = supabaseObjectUrl(
            $supabaseUrl,
            $supabaseBucket,
            $photoPath
        );

        try {
            $storageResponse = supabaseStorageRequest(
                'POST',
                $objectUrl,
                $supabaseServiceRoleKey,
                $photoUpload['bytes'],
                $photoUpload['mime_type']
            );

            if ($storageResponse['status'] >= 200 && $storageResponse['status'] < 300) {
                $photoUploaded = true;
            } else {
                $storageDetails = json_decode($storageResponse['body'], true);
                $storageMessage = is_array($storageDetails)
                    ? (string)($storageDetails['message'] ?? $storageDetails['error'] ?? '')
                    : '';

                error_log(
                    'MDRRMO Supabase Storage upload failed. HTTP ' .
                    $storageResponse['status'] . '. ' .
                    substr($storageMessage, 0, 500)
                );

                $photoStorageError =
                    'The emergency report was saved, but the photo could not be uploaded to Supabase Storage.';
                $photoPath = null;
            }
        } catch (Throwable $storageException) {
            error_log(
                'MDRRMO Supabase Storage exception: ' .
                get_class($storageException) . ': ' .
                $storageException->getMessage()
            );

            $photoStorageError =
                'The emergency report was saved, but the photo upload could not be completed.';
            $photoPath = null;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | SAVE OBJECT PATH IN THE EXISTING photo_path COLUMN
    |--------------------------------------------------------------------------
    */
    if ($photoUploaded && $photoPath !== null) {
        $photoUpdate = $pdo->prepare(
            'UPDATE public.emergency_incidents
                SET photo_path = :photo_path,
                    updated_at = CURRENT_TIMESTAMP
              WHERE incident_id = :incident_id'
        );

        $photoUpdate->execute([
            ':photo_path' => $photoPath,
            ':incident_id' => $incidentId
        ]);

        if ($photoUpdate->rowCount() !== 1) {
            throw new RuntimeException(
                'The Supabase photo path could not be linked to its incident record.'
            );
        }

        $uploadedStorageObjectPath = $photoPath;
    }

    $pdo->commit();

    /*
    |--------------------------------------------------------------------------
    | SUCCESS RESPONSE
    |--------------------------------------------------------------------------
    | photo_url remains null because the bucket is private. photo_path is
    | the Supabase object path, not a public URL.
    |--------------------------------------------------------------------------
    */
    $response = [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => $incidentId,
        'reported_at' => $incident['reported_at'],
        'photo_uploaded' => $photoUploaded,
        'photo_url' => null,
        'photo_path' => $photoPath
    ];

    if ($photoUpload !== null && !$photoUploaded) {
        $response['photo_error'] = $photoStorageError
            ?? 'The report was saved, but the photo was not uploaded.';
        $response['message'] =
            'Emergency report submitted, but the photo could not be uploaded.';
    }

    respond(201, $response);

} catch (Throwable $e) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    /*
    |--------------------------------------------------------------------------
    | CLEAN UP STORAGE OBJECT IF DATABASE LINKING/COMMIT FAILED
    |--------------------------------------------------------------------------
    */
    if (
        is_string($uploadedStorageObjectPath) &&
        $uploadedStorageObjectPath !== '' &&
        is_string($supabaseUrl) &&
        is_string($supabaseServiceRoleKey) &&
        is_string($supabaseBucket)
    ) {
        try {
            $deleteUrl = supabaseObjectUrl(
                $supabaseUrl,
                $supabaseBucket,
                $uploadedStorageObjectPath
            );

            $deleteResponse = supabaseStorageRequest(
                'DELETE',
                $deleteUrl,
                $supabaseServiceRoleKey
            );

            if ($deleteResponse['status'] < 200 || $deleteResponse['status'] >= 300) {
                error_log(
                    'MDRRMO cleanup warning: could not remove orphaned Supabase object. HTTP ' .
                    $deleteResponse['status']
                );
            }
        } catch (Throwable $cleanupException) {
            error_log(
                'MDRRMO Supabase cleanup exception: ' .
                $cleanupException->getMessage()
            );
        }
    }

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

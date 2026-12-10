<?php

function eo_normalize_scope(string $value): string
{
    $value = trim($value);
    return function_exists('mb_strtolower')
        ? mb_strtolower($value, 'UTF-8')
        : strtolower($value);
}


function eo_parse_engines(string $value): array
{
    if (eo_normalize_scope($value) === 'general / unassigned engine') {
        return ['General / Unassigned Engine'];
    }

    $items = preg_split('/\s*(?:\/|,|;|\|)\s*/', trim($value));

    if (!is_array($items)) {
        return [];
    }

    $engines = [];

    foreach ($items as $item) {
        $clean = trim($item);
        if ($clean !== '') {
            $duplicate = false;
            foreach ($engines as $existing) {
                if (eo_normalize_scope($existing) === eo_normalize_scope($clean)) {
                    $duplicate = true;
                    break;
                }
            }
            if (!$duplicate) $engines[] = $clean;
        }
    }

    return array_values($engines);
}


function get_eo_scopes(
    mysqli $conn,
    int $user_id,
    string $category = ''
): array {

    if ($user_id <= 0) {
        return [];
    }

    $sql = "
        SELECT
            id,
            user_id,
            customer_id,
            customer_pic_id,
            engine_scope,
            category,
            can_access_all_customers,
            is_active
        FROM eo_assignments
        WHERE user_id = ?
          AND is_active = 1
    ";

    if ($category !== '') {
        $sql .= "
            AND (
                category IS NULL
                OR TRIM(category) = ''
                OR LOWER(TRIM(category)) = 'all'
                OR LOWER(TRIM(category)) = LOWER(?)
            )
        ";
    }

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        error_log('Failed to prepare the EO scope query: ' . $conn->error);
        return [];
    }

    if ($category !== '') {
        $stmt->bind_param('is', $user_id, $category);
    } else {
        $stmt->bind_param('i', $user_id);
    }

    if (!$stmt->execute()) {
        error_log('Failed to load the EO scope: ' . $stmt->error);
        $stmt->close();
        return [];
    }

    $result = $stmt->get_result();

    $scopes = [];

    while ($row = $result->fetch_assoc()) {

        $scopes[] = [
            'id' => (int)$row['id'],

            'user_id' => (int)$row['user_id'],

            'customer_id' => !empty($row['customer_id'])
                ? (int)$row['customer_id']
                : null,

            'customer_pic_id' => !empty($row['customer_pic_id'])
                ? (int)$row['customer_pic_id']
                : null,

            'engine_scope' => trim(
                (string)($row['engine_scope'] ?? '')
            ),

            'category' => trim(
                (string)($row['category'] ?? '')
            ),

            'can_access_all_customers' => (int)(
                $row['can_access_all_customers'] ?? 0
            ),

            'is_active' => (int)$row['is_active']
        ];
    }

    $stmt->close();

    return $scopes;
}


function eo_engine_matches(
    string $assigned_engine,
    string $requested_engine
): bool {

    $requested = eo_normalize_scope($requested_engine);

    if ($requested === '') {
        return false;
    }

    $assigned = eo_parse_engines($assigned_engine);

    // Engine kosong bukan berarti akses ke semua engine.
    if (empty($assigned)) {
        return false;
    }

    foreach ($assigned as $engine) {
        if (eo_normalize_scope($engine) === $requested) return true;
    }
    return false;
}


function eo_can_use_pic(
    array $scopes,
    int $customer_id,
    int $pic_id,
    string $pic_engine,
    string $category = ''
): bool {

    if (
        $customer_id <= 0 ||
        $pic_id <= 0 ||
        trim($pic_engine) === '' ||
        empty($scopes)
    ) {
        return false;
    }

    foreach ($scopes as $scope) {

        if (
            (int)($scope['customer_id'] ?? 0) !== $customer_id
        ) {
            continue;
        }

        $assigned_pic_id = $scope['customer_pic_id'] ?? null;

        if (
            $assigned_pic_id !== null &&
            (int)$assigned_pic_id !== $pic_id
        ) {
            continue;
        }

        $assigned_category = trim(
            (string)($scope['category'] ?? '')
        );

        if (
            $category !== '' &&
            $assigned_category !== '' &&
            strcasecmp($assigned_category, 'All') !== 0 &&
            strcasecmp($assigned_category, $category) !== 0
        ) {
            continue;
        }

        if (
            !eo_engine_matches(
                (string)($scope['engine_scope'] ?? ''),
                $pic_engine
            )
        ) {
            continue;
        }

        return true;
    }

    return false;
}


function eo_can_use_customer_and_engine(
    array $scopes,
    int $customer_id,
    string $engine_scope,
    int $pic_id = 0
): bool {

    if (
        $customer_id <= 0 ||
        trim($engine_scope) === '' ||
        empty($scopes)
    ) {
        return false;
    }

    foreach ($scopes as $scope) {

        if (
            (int)($scope['customer_id'] ?? 0) !== $customer_id
        ) {
            continue;
        }

        $assigned_pic_id = $scope['customer_pic_id'] ?? null;

        if (
            $assigned_pic_id !== null &&
            $pic_id > 0 &&
            (int)$assigned_pic_id !== $pic_id
        ) {
            continue;
        }

        if (
            !eo_engine_matches(
                (string)($scope['engine_scope'] ?? ''),
                $engine_scope
            )
        ) {
            continue;
        }

        return true;
    }

    return false;
}

function eo_engine_type_from_scope(string $engine_scope): string
{
    $s = trim($engine_scope);
    if ($s === '' || stripos($s, 'General / Unassigned') === 0) {
        return '';
    }
    return $s;
}


/**
 * Satu assignment EO bisa mengikat PIC tertentu (customer_pic_id terisi) atau seluruh PIC
 * milik customer (customer_pic_id NULL). Karena container engine kini dipisah per PIC,
 * fungsi ini mengurai assignment menjadi daftar container konkret:
 *   [ ['customer_pic_id' => int, 'pic_name' => string, 'engines' => string[]], ... ]
 * Engine pada assignment tanpa PIC hanya dipakai pada PIC yang memang memiliki engine tersebut.
 */
function eo_expand_assignment_pics(mysqli $conn, array $assignment): array
{
    $cid = (int)($assignment['customer_id'] ?? 0);
    if ($cid <= 0) {
        return [];
    }
    $assigned_engine = (string)($assignment['engine_scope'] ?? '');
    $pic_id = (int)($assignment['customer_pic_id'] ?? 0);

    $sql = "SELECT id, pic_name, engine_scope FROM customer_pics WHERE customer_id = ? AND is_active = 1";
    if ($pic_id > 0) {
        $sql .= " AND id = ?";
    }
    $sql .= " ORDER BY id ASC";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return [];
    }
    if ($pic_id > 0) {
        $stmt->bind_param('ii', $cid, $pic_id);
    } else {
        $stmt->bind_param('i', $cid);
    }
    $stmt->execute();
    $res = $stmt->get_result();

    $out = [];
    while ($pic = $res->fetch_assoc()) {
        $pic_engines = eo_parse_engines((string)($pic['engine_scope'] ?? ''));
        $engines = [];
        foreach (eo_parse_engines($assigned_engine) as $eng) {
            if ($pic_id > 0) {
                // Assignment khusus PIC: engine assignment dipakai apa adanya.
                $engines[] = $eng;
                continue;
            }
            foreach ($pic_engines as $pe) {
                if (eo_normalize_scope($pe) === eo_normalize_scope($eng)) {
                    $engines[] = $pe;
                    break;
                }
            }
        }
        if (!empty($engines)) {
            $out[] = [
                'customer_pic_id' => (int)$pic['id'],
                'pic_name'        => (string)($pic['pic_name'] ?? ''),
                'engines'         => $engines,
            ];
        }
    }
    $stmt->close();
    return $out;
}

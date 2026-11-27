<?php
/* Shared, validated filters for the analytics dashboard and CSV reports. */

function parseAnalyticsFilters(array $input, string $defaultStatus = 'active', bool $withRequestDates = false): array {
    $read = static function (string $key) use ($input): string {
        $value = $input[$key] ?? '';
        if (!is_scalar($value)) {
            throw new InvalidArgumentException('A filter value is invalid.');
        }
        return trim((string) $value);
    };

    $readId = static function (string $key, string $label) use ($read): ?int {
        $value = $read($key);
        if ($value === '') return null;
        if (!ctype_digit($value) || (int) $value < 1) {
            throw new InvalidArgumentException("Choose a valid {$label}.");
        }
        return (int) $value;
    };

    $readYear = static function (string $key, string $label) use ($read): ?int {
        $value = $read($key);
        if ($value === '') return null;
        if (!ctype_digit($value) || (int) $value < 1900 || (int) $value > 2200) {
            throw new InvalidArgumentException("Enter a valid {$label} year.");
        }
        return (int) $value;
    };

    $readDate = static function (string $key, string $label) use ($read): ?string {
        $value = $read($key);
        if ($value === '') return null;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            throw new InvalidArgumentException("Enter a valid {$label} date.");
        }
        [$year, $month, $day] = array_map('intval', explode('-', $value));
        if (!checkdate($month, $day, $year)) {
            throw new InvalidArgumentException("Enter a valid {$label} date.");
        }
        return $value;
    };

    $filters = [
        'college_id' => $readId('college_id', 'college'),
        'program_id' => $readId('program_id', 'program'),
        'year_from' => $readYear('year_from', 'starting'),
        'year_to' => $readYear('year_to', 'ending'),
        'upload_from' => $readDate('upload_from', 'upload start'),
        'upload_to' => $readDate('upload_to', 'upload end'),
        'access' => $read('access'),
        'work_status' => $read('work_status') ?: $defaultStatus,
        'request_from' => $withRequestDates ? $readDate('request_from', 'request start') : null,
        'request_to' => $withRequestDates ? $readDate('request_to', 'request end') : null,
    ];

    if ($filters['year_from'] !== null && $filters['year_to'] !== null
        && $filters['year_from'] > $filters['year_to']) {
        throw new InvalidArgumentException('The starting year must not be after the ending year.');
    }
    if ($filters['upload_from'] !== null && $filters['upload_to'] !== null
        && $filters['upload_from'] > $filters['upload_to']) {
        throw new InvalidArgumentException('The upload start date must not be after the end date.');
    }
    if ($filters['request_from'] !== null && $filters['request_to'] !== null
        && $filters['request_from'] > $filters['request_to']) {
        throw new InvalidArgumentException('The request start date must not be after the end date.');
    }
    if (!in_array($filters['access'], ['', 'public', 'restricted'], true)) {
        throw new InvalidArgumentException('Choose a valid access level.');
    }
    if (!in_array($filters['work_status'], ['all', 'active', 'archived'], true)) {
        throw new InvalidArgumentException('Choose a valid research status.');
    }

    return $filters;
}

function appendAnalyticsCatalogConditions(
    array $filters,
    array &$conditions,
    array &$params,
    string $programAlias = 'p',
    string $collegeAlias = 'c'
): void {
    if ($filters['college_id'] !== null) {
        $conditions[] = "{$collegeAlias}.college_id = ?";
        $params[] = $filters['college_id'];
    }
    if ($filters['program_id'] !== null) {
        $conditions[] = "{$programAlias}.prog_id = ?";
        $params[] = $filters['program_id'];
    }
}

function appendAnalyticsWorkConditions(
    array $filters,
    array &$conditions,
    array &$params,
    string $workAlias = 'rw'
): void {
    if ($filters['work_status'] !== 'all') {
        $conditions[] = "{$workAlias}.work_status::text = ?";
        $params[] = $filters['work_status'];
    }
    if ($filters['year_from'] !== null) {
        $conditions[] = "{$workAlias}.year_completed >= ?";
        $params[] = $filters['year_from'];
    }
    if ($filters['year_to'] !== null) {
        $conditions[] = "{$workAlias}.year_completed <= ?";
        $params[] = $filters['year_to'];
    }
    if ($filters['upload_from'] !== null) {
        $conditions[] = "{$workAlias}.upload_date >= ?::date";
        $params[] = $filters['upload_from'];
    }
    if ($filters['upload_to'] !== null) {
        $conditions[] = "{$workAlias}.upload_date < (?::date + INTERVAL '1 day')";
        $params[] = $filters['upload_to'];
    }
    if ($filters['access'] !== '') {
        $conditions[] = "{$workAlias}.access_status::text = ?";
        $params[] = $filters['access'];
    }
}

function appendAnalyticsRequestDateConditions(
    array $filters,
    array &$conditions,
    array &$params,
    string $requestAlias = 'r'
): void {
    if ($filters['request_from'] !== null) {
        $conditions[] = "{$requestAlias}.request_date >= ?::date";
        $params[] = $filters['request_from'];
    }
    if ($filters['request_to'] !== null) {
        $conditions[] = "{$requestAlias}.request_date < (?::date + INTERVAL '1 day')";
        $params[] = $filters['request_to'];
    }
}

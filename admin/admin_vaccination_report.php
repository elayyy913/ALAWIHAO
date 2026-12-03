<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../db_connect.php';

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['Admin', 'Super Admin'], true)) {
    header('Location: ../login.php');
    exit();
}

$category = $_GET['category'] ?? '';
if (!in_array($category, ['maternal', 'child'], true)) {
    http_response_code(400);
    exit('Select a valid vaccination report category.');
}

$unlinkedRecords = 0;

if ($category === 'maternal') {
    $vaccineColumnResult = $conn->query("SHOW COLUMNS FROM maternal_records LIKE 'vaccine_given'");
    if (!$vaccineColumnResult) {
        error_log('Could not check maternal vaccine report schema: ' . $conn->error);
        http_response_code(500);
        exit('Could not generate the maternal vaccination report.');
    }
    $hasVaccineColumn = $vaccineColumnResult->num_rows > 0;
    $vaccineColumnResult->free();
    $vaccineName = $hasVaccineColumn
        ? "COALESCE(NULLIF(TRIM(m.vaccine_given), ''), 'Tetanus-containing vaccine')"
        : "'Tetanus-containing vaccine'";
    $vaccineFilter = $hasVaccineColumn
        ? "((m.vaccine_given IS NOT NULL AND TRIM(m.vaccine_given) <> '') OR (m.tetanus_vaccine_date IS NOT NULL AND m.tetanus_vaccine_date <> '0000-00-00'))"
        : "(m.tetanus_vaccine_date IS NOT NULL AND m.tetanus_vaccine_date <> '0000-00-00')";
    $maternalAmountColumn = $conn->query("SHOW COLUMNS FROM maternal_records LIKE 'vaccine_amount'");
    $maternalAmountUnitColumn = $conn->query("SHOW COLUMNS FROM maternal_records LIKE 'vaccine_amount_unit'");
    if (!$maternalAmountColumn || !$maternalAmountUnitColumn) {
        error_log('Could not check maternal vaccine amount report schema: ' . $conn->error);
        http_response_code(500);
        exit('Could not generate the maternal vaccination report.');
    }
    $maternalAmountSql = $maternalAmountColumn->num_rows > 0 ? 'm.vaccine_amount' : 'NULL';
    $maternalAmountUnitSql = $maternalAmountUnitColumn->num_rows > 0 ? 'm.vaccine_amount_unit' : 'NULL';
    $sql = "SELECT r.id AS patient_id,
            TRIM(CONCAT_WS(' ', NULLIF(TRIM(r.client_fname), ''), NULLIF(TRIM(r.client_mi), ''), NULLIF(TRIM(r.client_lname), ''))) AS patient_name,
            {$vaccineName} AS vaccine_name,
            COALESCE(NULLIF(m.tetanus_vaccine_date, '0000-00-00'), m.checkup_date) AS administered_date,
            m.provider_name AS administered_by,
            {$maternalAmountSql} AS vaccine_amount,
            {$maternalAmountUnitSql} AS vaccine_amount_unit
        FROM maternal_records m
        INNER JOIN maternal_registration r ON r.id = m.mother_id
        WHERE r.status = 'Approved' AND {$vaccineFilter}
        ORDER BY administered_date DESC, patient_name ASC";
    $title = 'Maternal Vaccination Report';
    $backUrl = 'admin_maternal_hr.php';
} else {
    $sql = "SELECT c.id AS patient_id, c.child_name AS patient_name,
            ir.vaccine_taken AS vaccine_name,
            COALESCE(NULLIF(ir.vaccine_date, '0000-00-00'), DATE(ir.created_at)) AS administered_date,
            ir.administered_by,
            ir.vaccine_amount,
            ir.vaccine_amount_unit
        FROM infant_records ir
        INNER JOIN children c ON c.id = ir.child_id
        WHERE c.status = 'Approved'
          AND ir.vaccine_taken IS NOT NULL
          AND TRIM(ir.vaccine_taken) <> ''
          AND LOWER(TRIM(ir.vaccine_taken)) <> 'none'
        ORDER BY administered_date DESC, patient_name ASC";
    $title = 'Child Vaccination Report';
    $backUrl = 'admin_child_hr.php';

    $unlinkedResult = $conn->query("SELECT COUNT(*) AS record_count
        FROM infant_records ir
        LEFT JOIN children c ON c.id = ir.child_id AND c.status = 'Approved'
        WHERE c.id IS NULL
          AND ir.vaccine_taken IS NOT NULL
          AND TRIM(ir.vaccine_taken) <> ''
          AND LOWER(TRIM(ir.vaccine_taken)) <> 'none'");
    if (!$unlinkedResult) {
        error_log('Could not count unlinked child vaccination records: ' . $conn->error);
        http_response_code(500);
        exit('Could not check for unlinked child vaccination records.');
    }
    $unlinkedRecords = (int) $unlinkedResult->fetch_assoc()['record_count'];
    $unlinkedResult->free();
}

$result = $conn->query($sql);
if (!$result) {
    error_log('Could not load patient vaccination report: ' . $conn->error);
    http_response_code(500);
    exit('Could not load vaccination records for this report.');
}

$records = [];
$uniquePatients = [];
while ($row = $result->fetch_assoc()) {
    $records[] = $row;
    $uniquePatients[(string) $row['patient_id']] = true;
}
$result->free();

if ($category === 'child') {
    $legacyResult = $conn->query("SELECT id AS patient_id, child_name AS patient_name,
            vaccine_taken, administered_by
        FROM children
        WHERE status = 'Approved'
          AND vaccine_taken IS NOT NULL
          AND TRIM(vaccine_taken) <> ''
          AND LOWER(TRIM(vaccine_taken)) <> 'none'");
    if (!$legacyResult) {
        error_log('Could not load legacy child vaccination records: ' . $conn->error);
        http_response_code(500);
        exit('Could not load legacy child vaccination records.');
    }

    $vaccineNames = [
        'bcg' => 'BCG Vaccine',
        'hepa b' => 'Hepatitis B Vaccine',
        'hepatitis b' => 'Hepatitis B Vaccine',
        'pentavalent' => 'Pentavalent Vaccine (DPT-Hep B-HIB)',
        'opv' => 'Oral Polio Vaccine (OPV)',
        'ipv' => 'Inactivated Polio Vaccine (IPV)',
        'pcv' => 'Pneumococcal Conjugate Vaccine (PCV)',
        'mmr' => 'Measles, Mumps, Rubella Vaccine (MMR)',
    ];
    $normalizeVaccineName = static function ($value): string {
        $name = strtolower(trim((string) $value));
        $name = preg_replace('/\s*\(\d{4}-\d{2}-\d{2}\)\s*/', ' ', $name);
        $name = preg_replace('/\b(?:dose\s*\d+|\d+(?:st|nd|rd|th)?\s*dose)\b/i', ' ', $name);
        $name = preg_replace('/\bvaccine\b/i', ' ', $name);
        return trim(preg_replace('/[^a-z0-9]+/i', ' ', $name));
    };

    while ($child = $legacyResult->fetch_assoc()) {
        $legacyVaccines = trim((string) $child['vaccine_taken']);
        preg_match_all('/\b(BCG|Hepa(?:titis)?\s*B|Pentavalent|OPV|IPV|PCV|MMR)\b/i', $legacyVaccines, $matches, PREG_OFFSET_CAPTURE);
        $legacyRows = [];

        foreach ($matches[1] as $index => $match) {
            $key = strtolower(preg_replace('/\s+/', ' ', trim($match[0])));
            $segmentStart = $match[1];
            $nextSegmentStart = $matches[1][$index + 1][1] ?? strlen($legacyVaccines);
            $segment = substr($legacyVaccines, $segmentStart, $nextSegmentStart - $segmentStart);
            $date = null;
            if (preg_match('/\b(20\d{2}-\d{2}-\d{2})\b/', $segment, $dateMatch)) {
                $date = $dateMatch[1];
            }
            $dose = null;
            if (preg_match('/\b(?:dose\s*(\d+)|(\d+)(?:st|nd|rd|th)?\s*dose)\b/i', $segment, $doseMatch)) {
                $dose = ($doseMatch[1] ?? '') !== '' ? $doseMatch[1] : ($doseMatch[2] ?? null);
            }

            $legacyRows[] = [
                'patient_id' => $child['patient_id'],
                'patient_name' => $child['patient_name'],
                'vaccine_name' => ($vaccineNames[$key] ?? trim($match[0])) . ($dose !== null ? ' - Dose ' . $dose : ''),
                'administered_date' => $date,
                'administered_by' => $child['administered_by'],
                'vaccine_amount' => null,
                'vaccine_amount_unit' => null,
            ];
        }

        if (!$legacyRows) {
            $date = null;
            if (preg_match('/\b(20\d{2}-\d{2}-\d{2})\b/', $legacyVaccines, $dateMatch)) {
                $date = $dateMatch[1];
            }
            $legacyRows[] = [
                'patient_id' => $child['patient_id'],
                'patient_name' => $child['patient_name'],
                'vaccine_name' => $legacyVaccines,
                'administered_date' => $date,
                'administered_by' => $child['administered_by'],
                'vaccine_amount' => null,
                'vaccine_amount_unit' => null,
            ];
        }

        foreach ($legacyRows as $legacyRow) {
            $legacyDate = (string) ($legacyRow['administered_date'] ?? '');
            $isDuplicate = false;
            foreach ($records as $record) {
                if ((string) $record['patient_id'] === (string) $legacyRow['patient_id']
                    && $normalizeVaccineName($record['vaccine_name']) === $normalizeVaccineName($legacyRow['vaccine_name'])
                    && substr((string) ($record['administered_date'] ?? ''), 0, 10) === $legacyDate) {
                    $isDuplicate = true;
                    break;
                }
            }
            if (!$isDuplicate) {
                $records[] = $legacyRow;
                $uniquePatients[(string) $legacyRow['patient_id']] = true;
            }
        }
    }
    $legacyResult->free();

    usort($records, static function ($left, $right): int {
        $dateOrder = strcmp((string) ($right['administered_date'] ?? ''), (string) ($left['administered_date'] ?? ''));
        return $dateOrder !== 0 ? $dateOrder : strcasecmp((string) $left['patient_name'], (string) $right['patient_name']);
    });
}

$downloadWord = ($_GET['format'] ?? '') === 'word';
$embeddedPreview = ($_GET['embedded'] ?? '') === '1';
if ($downloadWord) {
    header('Content-Type: application/msword; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $category . '-vaccination-report-' . date('Y-m-d') . '.doc"');
} else {
    header('Content-Type: text/html; charset=UTF-8');
}

$formatDate = static function ($value): string {
    if (empty($value) || $value === '0000-00-00') {
        return 'Not recorded';
    }
    $timestamp = strtotime((string) $value);
    return $timestamp === false ? 'Not recorded' : date('M j, Y', $timestamp);
};
$logoPath = __DIR__ . '/../images/logo.jpg';
$logoContents = is_readable($logoPath) ? file_get_contents($logoPath) : false;
if ($logoContents === false) {
    http_response_code(500);
    exit('Could not load the Alawihao logo for the patient vaccination report.');
}
$logoData = 'data:image/jpeg;base64,' . base64_encode($logoContents);
$generatedAt = date('F j, Y g:i A');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></title>
    <style>
        body { font-family: Arial, sans-serif; color: #222; margin: 32px; }
        .report { max-width: 1100px; margin: 0 auto; }
        .report-header { width: 100%; border-bottom: 2px solid #43533a; margin-bottom: 22px; padding-bottom: 14px; }
        .report-header td { border: 0; padding: 0; vertical-align: middle; }
        .report-logo-cell { width: 105px; }
        .report-logo { display: block; width: 88px; height: 88px; object-fit: contain; }
        .report-identity { text-align: center; }
        .report-identity p { margin: 0 0 5px; font-size: 11px; }
        .report-identity h1 { margin: 0 0 4px; color: #26351f; font-size: 19px; letter-spacing: .6px; }
        .report-identity h2 { margin: 0; color: #43533a; font-size: 14px; }
        .report-title { margin: 20px 0 5px; text-align: center; font-size: 17px; }
        .report-date { margin: 0 0 18px; color: #555; font-size: 12px; text-align: center; }
        .report-summary { margin: 0 0 12px; font-size: 13px; }
        .report-preview-note { margin: 0 0 14px; color: #58615a; font-size: 12px; text-align: center; }
        .report-table { width: 100%; border-collapse: collapse; }
        .report-table th, .report-table td { border: 1px solid #aab2a4; padding: 9px 10px; text-align: left; }
        .report-table th { background: #e9eee4; }
        .report-actions { display: flex; justify-content: center; gap: 8px; margin-bottom: 18px; }
        .report-actions a, .report-actions button { padding: 8px 14px; cursor: pointer; border: 0; border-radius: 5px; background: #60764d; color: #fff; text-decoration: none; }
        .report-actions .secondary { background: #4a5568; }
        body.embedded-preview { margin: 16px; }
        @page { margin: 0; }
        @media print {
            body { margin: 12mm; }
            .report-actions { display: none; }
            tr { page-break-inside: avoid; }
        }
    </style>
</head>
<body class="<?= $embeddedPreview ? 'embedded-preview' : '' ?>">
<main class="report">
    <?php if (!$downloadWord && !$embeddedPreview): ?>
    <div class="report-actions">
        <a class="secondary" href="<?= htmlspecialchars($backUrl, ENT_QUOTES, 'UTF-8') ?>">Back to health records</a>
        <a href="?category=<?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8') ?>&amp;format=word">Download Word</a>
        <button type="button" onclick="window.print()">Print / Save as PDF</button>
    </div>
    <?php endif; ?>
    <table class="report-header">
        <tr>
            <td class="report-logo-cell"><img class="report-logo" src="<?= $logoData ?>" alt="Barangay Alawihao seal"></td>
            <td class="report-identity">
                <p>Municipality of Daet &bull; Province of Camarines Norte</p>
                <h1>ALAWIHAO HEALTH CENTER</h1>
                <h2>Brgy. Alawihao, Daet, Camarines Norte</h2>
            </td>
            <td class="report-logo-cell"></td>
        </tr>
    </table>
    <h2 class="report-title"><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></h2>
    <p class="report-date">Vaccination records | Generated <?= htmlspecialchars($generatedAt, ENT_QUOTES, 'UTF-8') ?></p>
    <?php if (!$downloadWord && !$embeddedPreview): ?>
    <p class="report-preview-note">Report preview — review the records below, then choose Print / Save as PDF when ready.</p>
    <?php endif; ?>
    <p class="report-summary">
        Recorded vaccinations: <strong><?= count($records) ?></strong>
        &nbsp; | &nbsp; Patients vaccinated: <strong><?= count($uniquePatients) ?></strong>
    </p>
    <?php if ($category === 'child' && $unlinkedRecords > 0): ?>
    <p role="status" style="margin:0 0 12px; padding:10px 12px; border:1px solid #e6c46a; background:#fff8df; color:#684f12; font-size:12px;">
        <?= $unlinkedRecords ?> administered vaccine record(s) are excluded because they are not linked to an approved child. Correct the child association before these records can appear in the report.
    </p>
    <?php endif; ?>
    <table class="report-table">
        <thead>
            <tr>
                <th>Patient Name</th>
                <th>Vaccine / Dose</th>
                <th>Amount Administered</th>
                <th>Date Administered</th>
                <th>Administered By</th>
            </tr>
        </thead>
        <tbody>
            <?php if ($records): ?>
                <?php foreach ($records as $record): ?>
                <tr>
                    <td><?= htmlspecialchars($record['patient_name'] ?: 'Not recorded', ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars($record['vaccine_name'] ?: 'Not recorded', ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= !empty($record['vaccine_amount']) && !empty($record['vaccine_amount_unit'])
                        ? htmlspecialchars($record['vaccine_amount'] . ' ' . $record['vaccine_amount_unit'], ENT_QUOTES, 'UTF-8')
                        : 'Not recorded' ?></td>
                    <td><?= htmlspecialchars($formatDate($record['administered_date']), ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars($record['administered_by'] ?: 'Not recorded', ENT_QUOTES, 'UTF-8') ?></td>
                </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr><td colspan="5">No administered vaccine records were found.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
</main>
</body>
</html>

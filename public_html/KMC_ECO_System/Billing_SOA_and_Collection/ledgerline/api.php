<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/shared/ecosystem_core.php';
kmc_require_system_login('billing');
session_write_close();

const DOCUMENTS = ['invoice' => 'INV', 'bill' => 'BILL', 'estimate' => 'EST', 'purchase-order' => 'PO'];
const SETTLEMENTS = ['payment', 'credit', 'refund'];

function today(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
}

function validDate($value): bool
{
    if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)) {
        return false;
    }
    return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
}

function requireValue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new InvalidArgumentException($message);
    }
}

function clean($value): string
{
    return is_string($value) ? mb_substr(trim($value), 0, 500, 'UTF-8') : '';
}

function cents($value): int
{
    requireValue(is_scalar($value) && preg_match('/^\d{1,9}(\.\d{1,2})?$/D', (string) $value) === 1,
        'Enter a valid amount with up to two decimal places.');
    $parts = explode('.', (string) $value);
    return (int) $parts[0] * 100 + (int) str_pad($parts[1] ?? '', 2, '0');
}

function uuid(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

function snapshot(PDO $db): array
{
    $records = [];
    $totals = [];
    $converted = [];
    foreach ($db->query('SELECT data FROM records ORDER BY seq') as $row) {
        $record = json_decode($row['data'], true, 512, JSON_THROW_ON_ERROR);
        $records[] = $record;
        if (isset($record['sourceId'])) {
            $converted[$record['sourceId']] = true;
        }
        if (isset($record['documentId'])) {
            $id = $record['documentId'];
            $type = $record['type'];
            $totals[$id][$type] = ($totals[$id][$type] ?? 0) + $record['amount'];
        }
    }

    $asOf = today();
    $documents = [];
    foreach ($records as $record) {
        if (!isset(DOCUMENTS[$record['type']])) {
            continue;
        }
        $amounts = $totals[$record['id']] ?? [];
        $paid = ($amounts['payment'] ?? 0) - ($amounts['refund'] ?? 0);
        $credited = $amounts['credit'] ?? 0;
        $balance = $record['total'] - $paid - $credited;
        $status = 'Open';
        if (in_array($record['type'], ['estimate', 'purchase-order'], true)) {
            $status = isset($converted[$record['id']]) ? 'Converted' : 'Open';
        } elseif ($balance === 0) {
            $status = 'Settled';
        } elseif ($record['due'] < $asOf) {
            $status = 'Overdue';
        } elseif ($balance < $record['total']) {
            $status = 'Partially settled';
        }
        $documents[] = $record + compact('paid', 'credited', 'balance', 'status');
    }
    return ['version' => 1, 'currency' => 'PHP', 'asOf' => $asOf, 'documents' => $documents, 'records' => $records];
}

function findDocument(array $state, $id): ?array
{
    foreach ($state['documents'] as $document) {
        if ($document['id'] === $id) {
            return $document;
        }
    }
    return null;
}

function createRecord(array $input, array $state): array
{
    $type = $input['type'] ?? '';
    requireValue(is_string($type), 'Unknown record type.');
    $base = ['id' => uuid(), 'type' => $type, 'createdAt' => gmdate('Y-m-d\TH:i:s\Z')];
    $date = $input['date'] ?? null;
    $reference = clean($input['reference'] ?? null);
    requireValue(validDate($date), 'Enter a valid document or transaction date.');

    if (in_array($type, SETTLEMENTS, true)) {
        $doc = findDocument($state, $input['documentId'] ?? null);
        requireValue($doc !== null && in_array($doc['type'], ['invoice', 'bill'], true), 'Select an invoice or bill.');
        $amount = cents($input['amount'] ?? null);
        $limit = $type === 'refund' ? $doc['paid'] : $doc['balance'];
        requireValue($amount > 0 && $amount <= $limit, 'Amount exceeds the available balance.');
        requireValue($date >= $doc['date'] && $date <= $state['asOf'], 'Use a date between the document date and today.');
        return $base + compact('amount', 'date', 'reference') + ['documentId' => $doc['id']];
    }

    requireValue(isset(DOCUMENTS[$type]), 'Unknown document type.');
    $sourceId = $input['sourceId'] ?? null;
    $source = null;
    if ($sourceId !== null) {
        $source = findDocument($state, $sourceId);
        $target = $source ? (['estimate' => 'invoice', 'purchase-order' => 'bill'][$source['type']] ?? null) : null;
        requireValue($target === $type, 'Invalid source document.');
        requireValue($source['status'] !== 'Converted', 'This document has already been converted.');
    }
    $party = $source['party'] ?? clean($input['party'] ?? null);
    requireValue($party !== '', 'Enter a customer or supplier.');
    $due = $input['due'] ?? null;
    requireValue(validDate($due) && $date <= $due, 'The due date must be on or after the issue date.');
    $tin = $source['tin'] ?? clean($input['tin'] ?? null);
    $address = $source['address'] ?? clean($input['address'] ?? null);
    $lines = $source['lines'] ?? [];
    if (!$source) {
        $items = $input['lines'] ?? null;
        requireValue(is_array($items) && count($items) >= 1 && count($items) <= 100, 'Add between one and 100 line items.');
        foreach ($items as $item) {
            requireValue(is_array($item), 'Invalid line item.');
            $description = clean($item['description'] ?? null);
            $quantity = $item['quantity'] ?? null;
            $tax = $item['tax'] ?? null;
            requireValue($description !== '' && is_numeric($quantity) && (float) $quantity > 0 &&
                (float) $quantity <= 1000000 && in_array($tax, [0, 12, '0', '12'], true),
                'Check the description, quantity, and VAT rate.');
            $quantity = (float) $quantity;
            $tax = (int) $tax;
            $unitPrice = cents($item['unitPrice'] ?? null);
            $net = (int) round($quantity * $unitPrice);
            $vat = (int) round($net * $tax / 100);
            $lines[] = compact('description', 'quantity', 'unitPrice', 'tax', 'net', 'vat');
        }
    }
    $net = array_sum(array_column($lines, 'net'));
    $vat = array_sum(array_column($lines, 'vat'));
    $total = $net + $vat;
    requireValue($total > 0 && $total <= 9007199254740991, 'The total must be positive and within the supported range.');
    $sequence = 1;
    foreach ($state['documents'] as $document) {
        if ($document['type'] === $type) {
            $sequence++;
        }
    }
    $number = sprintf('%s-%05d', DOCUMENTS[$type], $sequence);
    return $base + compact('number', 'party', 'tin', 'address', 'reference', 'date', 'due', 'sourceId', 'lines', 'net', 'vat', 'total');
}

function respond(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($payload, JSON_THROW_ON_ERROR);
}

function api(): void
{
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $resource = $_GET['resource'] ?? '';
    $read = $method === 'GET' && $resource === 'billing';
    if (!$read && !($method === 'POST' && $resource === 'records')) {
        respond(404, ['error' => 'Endpoint not found.']);
        return;
    }

    try {
        $path = getenv('BILLING_DB') ?: dirname(__DIR__, 5) . DIRECTORY_SEPARATOR . 'kmc-ledgerline-data' . DIRECTORY_SEPARATOR . 'billing.sqlite';
        $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout = 5000');
        $db->exec('CREATE TABLE IF NOT EXISTS records (seq INTEGER PRIMARY KEY, id TEXT UNIQUE NOT NULL, type TEXT NOT NULL, data TEXT NOT NULL)');
        if ($read) {
            respond(200, snapshot($db));
            return;
        }

        if (!preg_match('~^application/json(?:;|$)~i', $_SERVER['CONTENT_TYPE'] ?? '')) {
            respond(415, ['error' => 'Send application/json.']);
            return;
        }
        $body = file_get_contents('php://input', false, null, 0, 100001);
        if ($body === false || strlen($body) > 100000) {
            respond(413, ['error' => 'Request too large.']);
            return;
        }
        $input = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        requireValue(is_array($input), 'Send a JSON record.');

        // Acquire the write lock before checking balances and allocating a number.
        $db->exec('BEGIN IMMEDIATE');
        try {
            $record = createRecord($input, snapshot($db));
            $insert = $db->prepare('INSERT INTO records(id, type, data) VALUES (?, ?, ?)');
            $insert->execute([$record['id'], $record['type'], json_encode($record, JSON_THROW_ON_ERROR)]);
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            $db->exec('ROLLBACK');
            throw $error;
        }
        respond(201, $record);
    } catch (InvalidArgumentException $error) {
        respond(400, ['error' => $error->getMessage()]);
    } catch (JsonException $error) {
        respond(400, ['error' => 'Invalid JSON.']);
    } catch (Throwable $error) {
        error_log($error->getMessage());
        respond(500, ['error' => 'The billing database is unavailable.']);
    }
}

api();



<?php
/**
 * CRM MRO TICKETING
 * Brevo Transactional Email Service
 *
 * PHP 8.4+
 *
 * Environment Variables:
 * BREVO_API_KEY
 * BREVO_SENDER_EMAIL
 * BREVO_SENDER_NAME
 * APP_BASE_URL
 */

declare(strict_types=1);

/**
 * Mengambil environment variable.
 */
function crmEmailEnv(string $key, string $default = ''): string
{
    $value = getenv($key);

    if ($value === false || trim($value) === '') {
        return $default;
    }

    return trim($value);
}

/**
 * Escape HTML.
 */
function crmEmailEscape(mixed $value): string
{
    return htmlspecialchars(
        (string) ($value ?? '-'),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

/**
 * Membuat URL aplikasi.
 */
function crmEmailAppUrl(string $path = ''): string
{
    $baseUrl = rtrim(crmEmailEnv('APP_BASE_URL'), '/');

    if ($baseUrl === '') {
        return '#';
    }

    $parts = parse_url($baseUrl);

    if (
        !$parts ||
        !isset($parts['scheme'], $parts['host']) ||
        !in_array($parts['scheme'], ['https', 'http'], true)
    ) {
        return '#';
    }

    if ($path === '') {
        return $baseUrl;
    }

    return $baseUrl . '/' . ltrim($path, '/');
}

/**
 * Template dasar email.
 */
function crmEmailLayout(
    string $title,
    string $heading,
    string $message,
    array $details = [],
    string $buttonText = 'Buka CRM MRO',
    string $buttonUrl = ''
): string {

    $rows = '';

    foreach ($details as $label => $value) {
        $rows .= '
            <tr>
                <td style="
                    padding:10px 12px;
                    border-bottom:1px solid #e5e7eb;
                    color:#64748b;
                    width:40%;
                ">
                    ' . crmEmailEscape($label) . '
                </td>
                <td style="
                    padding:10px 12px;
                    border-bottom:1px solid #e5e7eb;
                    color:#1e293b;
                    font-weight:600;
                ">
                    ' . crmEmailEscape($value) . '
                </td>
            </tr>';
    }

    $safeUrl = crmEmailEscape($buttonUrl);

    $button = '';

    if ($buttonUrl !== '' && $buttonUrl !== '#') {
        $button = '
            <div style="text-align:center;margin-top:28px;">
                <a href="' . $safeUrl . '" style="
                    display:inline-block;
                    background:#2563eb;
                    color:#ffffff;
                    text-decoration:none;
                    padding:13px 25px;
                    border-radius:7px;
                    font-weight:600;
                ">
                    ' . crmEmailEscape($buttonText) . '
                </a>
            </div>';
    }

    return '
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>' . crmEmailEscape($title) . '</title>
    </head>

    <body style="
        margin:0;
        padding:25px 12px;
        background:#f1f5f9;
        font-family:Arial,Helvetica,sans-serif;
    ">

        <div style="
            max-width:620px;
            margin:auto;
            background:#ffffff;
            border-radius:10px;
            overflow:hidden;
            border:1px solid #e2e8f0;
        ">

            <div style="
                background:#172554;
                padding:24px 30px;
                color:#ffffff;
            ">
                <div style="
                    font-size:20px;
                    font-weight:700;
                    letter-spacing:.3px;
                ">
                    CRM MRO TICKETING
                </div>

                <div style="
                    margin-top:6px;
                    color:#bfdbfe;
                    font-size:12px;
                ">
                    Notification Center
                </div>
            </div>

            <div style="padding:30px;">

                <h2 style="
                    margin:0 0 15px;
                    color:#0f172a;
                    font-size:21px;
                ">
                    ' . crmEmailEscape($heading) . '
                </h2>

                <p style="
                    color:#475569;
                    font-size:14px;
                    line-height:1.7;
                    margin-bottom:22px;
                ">
                    ' . crmEmailEscape($message) . '
                </p>

                ' . ($rows !== '' ? '
                <table style="
                    width:100%;
                    border-collapse:collapse;
                    font-size:13px;
                    background:#f8fafc;
                    border:1px solid #e2e8f0;
                ">
                    ' . $rows . '
                </table>
                ' : '') . '

                ' . $button . '

                <p style="
                    margin-top:30px;
                    color:#94a3b8;
                    font-size:12px;
                    line-height:1.6;
                ">
                    Email ini dikirim secara otomatis oleh sistem CRM MRO
                    Ticketing. Mohon tidak membalas email ini.
                </p>

            </div>

            <div style="
                background:#f8fafc;
                padding:17px;
                text-align:center;
                color:#94a3b8;
                font-size:11px;
                border-top:1px solid #e2e8f0;
            ">
                CRM MRO Ticketing &copy; ' . date('Y') . '
            </div>

        </div>

    </body>
    </html>';
}

/**
 * Menyiapkan template berdasarkan jenis notifikasi.
 *
 * Event:
 * ticket_created
 * ticket_revised
 * ticket_approved
 * ticket_rejected
 * engine_status_changed
 */
function crmBuildEmailNotification(
    string $event,
    array $data
): array {

    $ticketNumber = $data['ticket_number'] ?? '-';
    $engine = $data['engine'] ?? '-';
    $customer = $data['customer'] ?? '-';
    $actor = $data['actor'] ?? '-';
    $timestamp = $data['timestamp'] ?? date('d-m-Y H:i:s');

    $details = [
        'Nomor Ticket' => $ticketNumber,
        'Customer PIC' => $customer,
        'Engine' => $engine,
        'Aktivitas Oleh' => $actor,
        'Tanggal' => $timestamp,
    ];

    $url = crmEmailAppUrl(
        (string) ($data['link'] ?? '')
    );

    switch ($event) {

        case 'ticket_created':

            return [
                'subject' => 'Ticket Baru Dibuat - ' . $ticketNumber,
                'html' => crmEmailLayout(
                    'Ticket Baru',
                    'Ticket Baru Telah Dibuat',
                    'Sebuah ticket baru telah dibuat di sistem CRM MRO Ticketing. Silakan periksa detail ticket tersebut.',
                    $details,
                    'Lihat Ticket',
                    $url
                ),
                'text' => 'Ticket baru dibuat. Nomor: ' . $ticketNumber,
            ];

        case 'ticket_revised':

            return [
                'subject' => 'Ticket Direvisi Customer - ' . $ticketNumber,
                'html' => crmEmailLayout(
                    'Ticket Direvisi',
                    'Ticket Telah Direvisi',
                    'Customer PIC telah mengirimkan revisi terhadap ticket. Silakan periksa perubahan dan tindak lanjuti.',
                    $details,
                    'Periksa Revisi',
                    $url
                ),
                'text' => 'Ticket direvisi oleh Customer PIC. Nomor: ' . $ticketNumber,
            ];

        case 'ticket_approved':

            return [
                'subject' => 'Ticket Disetujui Customer - ' . $ticketNumber,
                'html' => crmEmailLayout(
                    'Ticket Disetujui',
                    'Ticket Telah Disetujui',
                    'Customer PIC telah menyetujui ticket. Silakan lanjutkan proses berikutnya.',
                    $details,
                    'Lihat Ticket',
                    $url
                ),
                'text' => 'Ticket disetujui Customer PIC. Nomor: ' . $ticketNumber,
            ];

        case 'ticket_rejected':

            return [
                'subject' => 'Ticket Ditolak Customer - ' . $ticketNumber,
                'html' => crmEmailLayout(
                    'Ticket Ditolak',
                    'Ticket Telah Ditolak',
                    'Customer PIC telah menolak ticket. Silakan periksa informasi ticket dan tindak lanjuti sesuai prosedur.',
                    $details,
                    'Periksa Ticket',
                    $url
                ),
                'text' => 'Ticket ditolak Customer PIC. Nomor: ' . $ticketNumber,
            ];

        case 'engine_status_changed':

            $details['Status Engine'] =
                $data['engine_status'] ?? '-';

            return [
                'subject' => 'Perubahan Status Engine - ' . $engine,
                'html' => crmEmailLayout(
                    'Status Engine Berubah',
                    'Status Engine Telah Berubah',
                    'Terdapat perubahan status pada engine yang terdaftar di CRM MRO Ticketing.',
                    $details,
                    'Lihat Engine',
                    $url
                ),
                'text' => 'Status engine berubah: ' . $engine,
            ];

        default:
            throw new InvalidArgumentException(
                'Jenis notifikasi tidak dikenali: ' . $event
            );
    }
}

/**
 * Mengirim email menggunakan Brevo API.
 *
 * $recipient dapat berupa:
 * 'user@example.com'
 *
 * atau:
 * [
 *     'email' => 'user@example.com',
 *     'name' => 'Nama Penerima'
 * ]
 */
function crmSendEmail(
    string|array $recipient,
    string $event,
    array $data
): array {

    if (!function_exists('curl_init')) {
        return [
            'success' => false,
            'message' => 'PHP cURL extension belum tersedia.',
        ];
    }

    $apiKey = crmEmailEnv('BREVO_API_KEY');
    $senderEmail = crmEmailEnv('BREVO_SENDER_EMAIL');
    $senderName = crmEmailEnv('BREVO_SENDER_NAME', 'CRM MRO Ticketing');

    if ($apiKey === '' || $senderEmail === '') {
        return [
            'success' => false,
            'message' => 'Konfigurasi Brevo belum lengkap.',
        ];
    }

    $recipientData = is_array($recipient)
        ? $recipient
        : ['email' => $recipient];

    $recipientEmail = trim(
        (string) ($recipientData['email'] ?? '')
    );

    $recipientName = trim(
        (string) ($recipientData['name'] ?? '')
    );

    if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        return [
            'success' => false,
            'message' => 'Alamat email penerima tidak valid.',
        ];
    }

    if (!filter_var($senderEmail, FILTER_VALIDATE_EMAIL)) {
        return [
            'success' => false,
            'message' => 'Alamat email pengirim tidak valid.',
        ];
    }

    try {
        $notification = crmBuildEmailNotification(
            $event,
            $data
        );

        $payload = [
            'sender' => [
                'name' => $senderName,
                'email' => $senderEmail,
            ],

            'to' => [
                [
                    'email' => $recipientEmail,
                    'name' => $recipientName !== ''
                        ? $recipientName
                        : $recipientEmail,
                ],
            ],

            'subject' => $notification['subject'],
            'htmlContent' => $notification['html'],
            'textContent' => $notification['text'],
        ];

        $jsonPayload = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );

        $curl = curl_init(
            'https://api.brevo.com/v3/smtp/email'
        );

        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $jsonPayload,

            CURLOPT_HTTPHEADER => [
                'accept: application/json',
                'api-key: ' . $apiKey,
                'content-type: application/json',
            ],

            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
        ]);

        $response = curl_exec($curl);

        $httpCode = (int) curl_getinfo(
            $curl,
            CURLINFO_HTTP_CODE
        );

        $curlError = curl_error($curl);

        curl_close($curl);

        if ($response === false) {
            error_log(
                '[CRM EMAIL] cURL error: ' . $curlError
            );

            return [
                'success' => false,
                'message' => 'Gagal menghubungi layanan email.',
            ];
        }

        $responseData = json_decode(
            $response,
            true
        );

        if ($httpCode >= 200 && $httpCode < 300) {
            return [
                'success' => true,
                'message' => 'Email berhasil diterima oleh Brevo.',
                'message_id' => $responseData['messageId'] ?? null,
            ];
        }

        error_log(
            '[CRM EMAIL] Brevo HTTP ' .
            $httpCode . ': ' . substr($response, 0, 1000)
        );

        return [
            'success' => false,
            'message' => 'Brevo menolak permintaan pengiriman email.',
            'http_code' => $httpCode,
        ];

    } catch (Throwable $e) {

        error_log(
            '[CRM EMAIL] ' . $e->getMessage()
        );

        return [
            'success' => false,
            'message' => 'Terjadi kesalahan saat menyiapkan email.',
        ];
    }
}

/**
 * Mengirim email uji coba.
 */
function crmSendTestEmail(string $recipient): array
{
    return crmSendEmail(
        $recipient,
        'ticket_created',
        [
            'ticket_number' => 'TEST-CRM-001',
            'engine' => 'CFM56-7B',
            'customer' => 'Customer Demo',
            'actor' => 'System Test',
            'timestamp' => date('d-m-Y H:i:s'),
            'link' => '',
        ]
    );
}

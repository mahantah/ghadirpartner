<?php
declare(strict_types=1);

function gp_review_membership(array $input, callable $review): array
{
    global $cfg;
    $mobile = null;
    $result = db(true, static function (array &$state) use ($input, $review, &$mobile) {
        $i = idx($state['registration_requests'], $input['id'] ?? 0);
        $before = $state['registration_requests'][$i] ?? [];
        $out = $review($state);
        $after = $state['registration_requests'][$i] ?? [];
        if (($before['status'] ?? 'pending') === 'pending'
            && !empty($before['mobile_verified_at'])
            && ($after['id'] ?? null) === ($before['id'] ?? null)
            && ($after['status'] ?? '') === 'approved'
            && !empty($out['ok']) && !empty($after['customer_id'])
            && ($after['mobile'] ?? '') === ($before['mobile'] ?? '')) {
            $mobile = $before['mobile'] ?? '';
        }
        return $out;
    });
    // The transaction has committed. Transport failure must never undo approval.
    if ($mobile !== null) {
        try {
            $token = trim((string) ($cfg['homa_api_token'] ?? ''));
            $endpoint = trim((string) ($cfg['homa_api_endpoint'] ?? 'https://www.homacrm.com/api/v1/external/messaging/send'));
            $sender = trim((string) ($cfg['homa_sender_id'] ?? $cfg['homa_sender_number'] ?? ''));
            $number = clean_mobile($mobile);
            if ($token === '' || $endpoint === '' || !preg_match('/^09[0-9]{9}$/D', $number)) {
                throw new RuntimeException();
            }
            $response = homa_token_send($endpoint, $token, $number,
                'عضویت شما در قدیر پارتنر تأیید شد. اکنون می‌توانید وارد اپلیکیشن شوید.', $sender);
            if (empty($response['meta']['ok'])) {
                throw new RuntimeException();
            }
        } catch (Throwable $e) {
            error_log('membership_approval_sms_failed request_id='.(int) ($input['id'] ?? 0));
        }
    }
    return $result;
}

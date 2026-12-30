<?php

namespace Unmai\Auth;

use RuntimeException;

final class Verification
{
    public function __construct(private string $apiKey, private string $server = 'https://unm.ai')
    {
        if (! $apiKey || preg_match('/[\r\n]/', $apiKey) || ! preg_match('~^https://[a-zA-Z0-9.-]+(:[0-9]+)?$~D', $server)) {
            throw new RuntimeException('Provide a verification API key and HTTPS origin.');
        }
    }

    public function send(string $channel, string $to, bool $consent, ?int $templateId = null, ?int $conversationId = null,
        ?int $ttlSeconds = null, ?string $idempotencyKey = null, bool $magicLink = false): array
    {
        if (! in_array($channel, ['sms', 'email', 'telegram', 'whatsapp'], true) || ! $consent) {
            throw new RuntimeException('Select a channel and confirm consent.');
        }

        if ($magicLink && $channel !== 'email') {
            throw new RuntimeException('Magic links require email.');
        }

        return $this->request('', array_filter([
            'channel' => $channel, ($channel === 'email' ? 'email' : 'phone') => $to, 'consent' => $consent,
            'template_id' => $templateId, 'conversation_id' => $conversationId, 'ttl_seconds' => $ttlSeconds,
            'idempotency_key' => $idempotencyKey, 'magic_link' => $magicLink ?: null,
        ], fn ($value) => $value !== null));
    }

    public function verify(string $id, string $otp, ?int $conversationId = null): array
    {
        return $this->confirm($id, ['otp' => $otp], $conversationId);
    }

    public function verifyMagicLink(string $id, string $token, ?int $conversationId = null): array
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $token)) {
            throw new RuntimeException('Invalid magic link.');
        }
        $result = $this->confirm($id, ['magic_token' => $token], $conversationId);
        if (($result['magic_link'] ?? null) !== true) {
            throw new RuntimeException('Verification mismatch.');
        }

        return $result;
    }

    private function confirm(string $id, array $proof, ?int $conversationId): array
    {
        if (! preg_match('/^[a-f0-9-]{36}$/iD', $id)) {
            throw new RuntimeException('Invalid verification ID.');
        }
        $data = $this->request('/'.$id.'/verify', $proof + ($conversationId === null ? [] : ['conversation_id' => $conversationId]));
        if ($data['id'] !== $id || ($data['status'] ?? null) !== 'verified' || ($data['conversation_id'] ?? null) !== $conversationId) {
            throw new RuntimeException('Verification mismatch.');
        }

        return $data;
    }

    private function request(string $path, array $fields): array
    {
        $curl = curl_init($this->server.'/api/v1/verifications/otp'.$path);
        curl_setopt_array($curl, [
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Bearer '.$this->apiKey],
            CURLOPT_POSTFIELDS => json_encode($fields, JSON_THROW_ON_ERROR),
            CURLOPT_TIMEOUT => 45, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $json = json_decode((string) $body, true);
        if (! in_array($status, [200, 201], true) || empty($json['data']['id']) || ($json['data']['single_use'] ?? null) !== true) {
            throw new RuntimeException('Verification request failed.', $status ?: 503);
        }

        return $json['data'];
    }
}

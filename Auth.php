<?php

namespace Unmai\Auth;

use RuntimeException;

final class Auth
{
    public function __construct(
        private string $origin,
        private string $client,
        private string $secret,
        private bool $chat = false,
        private string $server = 'https://unm.ai'
    ) {
        foreach ([$server, $origin] as $url) {
            if (! preg_match('~^https://[a-zA-Z0-9.-]+(:[0-9]+)?$~D', $url) || ! $client || ! $secret) {
                throw new RuntimeException('Configure HTTPS origins and credentials.');
            }
        }
    }

    private function call(string $action, array $fields): array
    {
        $curl = curl_init($this->server.'/api/unmai-auth/sdk/'.$action);
        curl_setopt_array($curl, [
            CURLOPT_USERPWD => $this->client.':'.$this->secret,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_POSTFIELDS => json_encode($fields, JSON_THROW_ON_ERROR),
            CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (! $body || $status !== 200 || ! is_array($json = json_decode($body, true))) {
            throw new RuntimeException('Authentication failed.', in_array($status, [400, 401, 403, 409, 422, 429], true) ? $status : 503);
        }

        return $json;
    }

    public function subject(array $state, string $ip): string
    {
        if (empty($state['token'])) {
            throw new RuntimeException('Sign in first.', 401);
        }
        $data = $this->call('me', ['ip' => $ip, 'token' => $state['token']]);
        if (empty($data['subject'])) {
            throw new RuntimeException('Invalid session.', 401);
        }

        return $data['subject'];
    }

    // Only the returned body is public. Persist state in a server-side session.
    public function handle(string $action, array $input, array &$state, string $ip, string $origin, bool $secure, callable $rotate): array
    {
        if (! $secure || $origin !== $this->origin || ! in_array($action, ['login', 'change', 'recover', 'backup', 'confirm', 'logout', 'me'], true)) {
            throw new RuntimeException('Invalid request.', 403);
        }
        $fields = ['ip' => $ip];
        if (isset($state['token'])) {
            $fields['token'] = $state['token'];
        }
        if ($action === 'confirm') {
            $fields['ticket'] = $state['ticket'] ?? '';
            $fields['otp'] = $input['otp'] ?? '';
        }
        if (in_array($action, ['login', 'change', 'recover'], true)) {
            $fields['phone'] = $input['phone'] ?? '';
        }
        if ($action === 'recover') {
            $fields['backup'] = $input['backup'] ?? '';
        }
        if ($action === 'login') {
            $fields['chat'] = $this->chat;
        }
        try {
            $data = $this->call($action, $fields);
        } catch (RuntimeException $e) {
            if ($action === 'logout' || ($action === 'me' && $e->getCode() === 401)) {
                $state = [];
                $rotate();
                $this->chatCookie('');
            }
            throw $e;
        }
        if ($action === 'confirm') {
            unset($state['ticket']);
        }
        if (isset($data['ticket'])) {
            $state['ticket'] = $data['ticket'];
        }
        if (isset($data['token']) || ! empty($data['signedOut'])) {
            $rotate();
            $state = isset($data['token']) ? ['token' => $data['token']] : [];
            $this->chatCookie($data['chatTicket'] ?? '');
        }

        return array_intersect_key($data, array_flip(['step', 'signedOut', 'backup', 'subject']));
    }

    private function chatCookie(string $value): void
    {
        if ($this->chat) {
            setcookie('__Host-unmai_chat', $value, [
                'expires' => $value ? time() + 3600 : 1, 'secure' => true, 'httponly' => true, 'samesite' => 'Lax', 'path' => '/',
            ]);
        }
    }
}

<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

/**
 * A machine's startup script (cloud-init / cloudbase-init user data), made of parts: the SSH key for templates that
 * take it by script, and a marketplace app's script. One part goes as it is; several become a MIME multipart
 * document, which both cloud-init and cloudbase-init read part by part.
 */
final class UserData
{
    /** @param  list<string|null>  $parts  each a `#cloud-config` document or a `#!` / `#ps1` script */
    public static function combine(array $parts): ?string
    {
        $parts = array_values(array_filter($parts, static fn (?string $p): bool => $p !== null && trim($p) !== ''));
        if ($parts === []) {
            return null;
        }
        if (count($parts) === 1) {
            return $parts[0];
        }
        $boundary = '==CLOUDPORTAL=='.bin2hex(random_bytes(8)).'==';
        $body = "Content-Type: multipart/mixed; boundary=\"{$boundary}\"\nMIME-Version: 1.0\n";
        foreach ($parts as $i => $part) {
            $type = str_starts_with(ltrim($part), '#cloud-config') ? 'text/cloud-config' : 'text/x-shellscript';
            $body .= "\n--{$boundary}\nContent-Type: {$type}; charset=\"utf-8\"\nMIME-Version: 1.0\nContent-Disposition: attachment; filename=\"part-{$i}\"\n\n".rtrim($part)."\n";
        }

        return $body."\n--{$boundary}--\n";
    }

    /** Puts the key in the default user's authorized keys (root allowed to sign in with it when that user is root). */
    public static function sshKey(string $username, string $publicKey): string
    {
        $user = json_encode($username, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $key = json_encode(trim($publicKey), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $username === 'root'
            ? "#cloud-config\ndisable_root: false\nusers:\n  - default\n  - name: root\n    ssh_authorized_keys:\n      - {$key}\n"
            : "#cloud-config\nusers:\n  - default\n  - name: {$user}\n    ssh_authorized_keys:\n      - {$key}\n";
    }
}

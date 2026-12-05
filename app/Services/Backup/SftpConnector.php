<?php

namespace App\Services\Backup;

use App\Services\Push\PushEndpoint;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use League\Flysystem\PhpseclibV3\SftpConnectionProvider;
use phpseclib3\Net\SSH2;
use Throwable;

/**
 * Opens SFTP connections to the address the guard checked. Bound in the
 * container so tests replace it.
 */
class SftpConnector
{
    /**
     * The SHA-256 fingerprint of the server's host key, in the form
     * ssh-keygen -l prints it: SHA256:<base64>. Nothing is sent but the
     * key exchange.
     *
     * @throws BackupTargetFailed
     */
    public function fingerprint(PushEndpoint $endpoint): string
    {
        try {
            $ssh = new SSH2($endpoint->address, $endpoint->port, 10);
            $key = $ssh->getServerPublicHostKey();
            $ssh->disconnect();
        } catch (Throwable) {
            throw new BackupTargetFailed(BackupTargetFailed::NOT_REACHABLE);
        }

        $blob = is_string($key) ? base64_decode(explode(' ', $key)[1] ?? '', true) : false;

        if (! is_string($blob) || $blob === '') {
            throw new BackupTargetFailed(BackupTargetFailed::NOT_REACHABLE);
        }

        return 'SHA256:'.rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }

    /**
     * The connection is opened on first use and refused when the host key
     * does not match.
     */
    public function filesystem(PushEndpoint $endpoint, string $root, string $username, string $password, string $hostKey): FilesystemOperator
    {
        $provider = new SftpConnectionProvider(
            host: $endpoint->address,
            username: $username,
            password: $password,
            port: $endpoint->port,
            timeout: 10,
            maxTries: 0,
            hostFingerprint: $hostKey,
        );

        return new Filesystem(new SftpAdapter($provider, $root === '' ? '/' : $root, detectMimeTypeUsingPath: true, disconnectOnDestruct: true));
    }
}

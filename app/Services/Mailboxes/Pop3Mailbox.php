<?php

namespace App\Services\Mailboxes;

/**
 * A bounce mailbox read over POP3 (RFC 1939, with STLS from RFC 2595). POP3 has no "read" flag:
 * messages are told apart by their UIDL, and the UIDLs already looked at are remembered — only
 * those still in the mailbox, so the list never grows beyond it. Of a new message only the headers
 * are read (TOP); the whole message is downloaded when asked for. Bounces can be deleted once
 * recorded; everything else stays on the server.
 */
final class Pop3Mailbox implements Mailbox
{
    /** How far back the first read looks: older messages are history. */
    public const int FIRST_READ_DAYS = 7;

    /** A server without TOP has whole messages downloaded to read their headers: not the huge ones. */
    public const int MAX_SIZE = 5 * 1024 * 1024;

    /** @var resource|null */
    private $stream;

    /** @var array<string, int> message numbers of what was listed, by UIDL */
    private array $numbers = [];

    /** @var array<string, string> whole messages already downloaded, by UIDL (servers without TOP) */
    private array $downloaded = [];

    /** @var list<string>|null */
    private ?array $seen = null;

    /** @var list<int> */
    private array $toDelete = [];

    private bool $connected = false;

    private bool $hasTop = true;

    /**
     * @param  array<string, mixed>  $settings  host, port, encryption (ssl, starttls or none), validate_cert, username, password, after (delete or keep)
     * @param  resource|null  $stream  a connection already open, for tests
     */
    public function __construct(private readonly array $settings, $stream = null)
    {
        $this->stream = $stream;
    }

    public function newMessages(array $state, int $limit): iterable
    {
        $this->connect();

        $listing = $this->listing();
        $first = ! isset($state['seen']);
        $before = array_flip(array_map('strval', (array) ($state['seen'] ?? [])));

        // What was looked at before and is still there; what has gone is forgotten.
        $this->seen = array_values(array_filter(array_column($listing, 'uidl'), fn (string $uidl): bool => isset($before[$uidl])));
        $count = 0;

        foreach ($listing as $number => $entry) {
            $uidl = $entry['uidl'];

            if (isset($before[$uidl])) {
                continue;
            }

            if ($count >= $limit) {
                break;
            }

            $headers = $this->headers($number, $uidl, $entry['size']);
            $this->seen[] = $uidl;

            if ($first && $this->isOlderThanFirstRead($headers)) {
                continue;
            }

            $count++;
            $this->numbers[$uidl] = $number;

            yield new MailboxMessage($uidl, $headers, $entry['size']);
        }
    }

    public function source(MailboxMessage $message): ?string
    {
        if (isset($this->downloaded[$message->id])) {
            return $this->downloaded[$message->id];
        }

        return isset($this->numbers[$message->id]) ? $this->retrieve($this->numbers[$message->id]) : null;
    }

    public function handled(MailboxMessage $message): void
    {
        if (($this->settings['after'] ?? 'delete') === 'delete' && isset($this->numbers[$message->id])) {
            $this->toDelete[] = $this->numbers[$message->id];
        }
    }

    public function state(): ?array
    {
        return $this->seen === null ? null : ['seen' => $this->seen];
    }

    public function count(): int
    {
        $this->connect();

        return (int) explode(' ', $this->command('STAT'))[0];
    }

    /**
     * Deletions take effect when the session ends with QUIT: a broken connection deletes nothing.
     */
    public function close(): void
    {
        if ($this->stream === null) {
            return;
        }

        try {
            if ($this->connected) {
                foreach ($this->toDelete as $number) {
                    $this->command("DELE {$number}");
                }

                $this->command('QUIT');
            }
        } catch (MailboxException) {
            // The connection is gone already: there is nothing left to end.
        } finally {
            fclose($this->stream);
            $this->stream = null;
            $this->connected = false;
        }
    }

    private function connect(): void
    {
        if ($this->connected) {
            return;
        }

        $host = (string) ($this->settings['host'] ?? '');
        $encryption = (string) ($this->settings['encryption'] ?? 'ssl');
        $port = (int) (($this->settings['port'] ?? null) ?: ($encryption === 'ssl' ? 995 : 110));
        $verify = (bool) ($this->settings['validate_cert'] ?? true);

        if ($this->stream === null) {
            $context = stream_context_create(['ssl' => ['verify_peer' => $verify, 'verify_peer_name' => $verify, 'allow_self_signed' => ! $verify, 'peer_name' => $host, 'SNI_enabled' => true]]);
            $stream = @stream_socket_client(($encryption === 'ssl' ? 'ssl' : 'tcp')."://{$host}:{$port}", $code, $error, 30, STREAM_CLIENT_CONNECT, $context);

            if ($stream === false) {
                throw new MailboxException("Could not connect to {$host}:{$port}: {$error}");
            }

            stream_set_timeout($stream, 30);
            $this->stream = $stream;
        }

        $this->expectOk($this->readLine(), 'greeting');

        if ($encryption === 'starttls') {
            $this->command('STLS');

            if (@stream_socket_enable_crypto($this->stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                throw new MailboxException('The server did not start TLS.');
            }
        }

        $this->command('USER '.$this->settings['username']);
        $this->command('PASS '.$this->settings['password'], 'PASS ***');
        $this->connected = true;
    }

    /**
     * Number, UIDL and size of every message, in the order of the mailbox (oldest first).
     *
     * @return array<int, array{uidl: string, size: int}>
     */
    private function listing(): array
    {
        $this->command('UIDL');
        $listing = [];

        foreach ($this->multiline() as $line) {
            [$number, $uidl] = array_pad(explode(' ', trim($line), 2), 2, '');

            if (ctype_digit($number) && $uidl !== '') {
                $listing[(int) $number] = ['uidl' => $uidl, 'size' => 0];
            }
        }

        $this->command('LIST');

        foreach ($this->multiline() as $line) {
            [$number, $size] = array_pad(explode(' ', trim($line), 2), 2, '0');

            if (isset($listing[(int) $number])) {
                $listing[(int) $number]['size'] = (int) $size;
            }
        }

        ksort($listing);

        return $listing;
    }

    /**
     * The headers of a message, read with TOP. A server that does not know TOP (it is optional)
     * gets the whole message asked for instead, once.
     */
    private function headers(int $number, string $uidl, int $size): string
    {
        if ($this->hasTop) {
            try {
                $this->command("TOP {$number} 0");

                return rtrim(implode("\r\n", $this->multiline()));
            } catch (MailboxException $exception) {
                if (! str_contains($exception->getMessage(), '-ERR')) {
                    throw $exception;
                }

                $this->hasTop = false;
            }
        }

        if ($size > self::MAX_SIZE) {
            return '';
        }

        $this->downloaded[$uidl] = $this->retrieve($number);

        return (string) (preg_split('/\r?\n\r?\n/', $this->downloaded[$uidl], 2)[0] ?? '');
    }

    private function retrieve(int $number): string
    {
        $this->command("RETR {$number}");

        return implode("\r\n", $this->multiline());
    }

    private function isOlderThanFirstRead(string $headers): bool
    {
        if (preg_match('/^Date:\s*(.+)$/im', $headers, $date) !== 1 || ($time = strtotime(trim($date[1]))) === false) {
            return false;
        }

        return $time < now()->subDays(self::FIRST_READ_DAYS)->getTimestamp();
    }

    /**
     * Sends a command; answers with what follows "+OK".
     */
    private function command(string $line, ?string $shown = null): string
    {
        if (@fwrite($this->stream, $line."\r\n") === false) {
            throw new MailboxException('The connection to the mailbox was lost.');
        }

        return $this->expectOk($this->readLine(), $shown ?? $line);
    }

    private function expectOk(string $response, string $command): string
    {
        if (! str_starts_with($response, '+OK')) {
            throw new MailboxException(trim("POP3 {$command}: {$response}"));
        }

        return trim(substr($response, 3));
    }

    /**
     * The lines of a multi-line answer, up to the line with a single dot, with dot-stuffing undone.
     *
     * @return list<string>
     */
    private function multiline(): array
    {
        $lines = [];

        while (($line = $this->readLine()) !== '.') {
            $lines[] = str_starts_with($line, '..') ? substr($line, 1) : $line;
        }

        return $lines;
    }

    private function readLine(): string
    {
        $line = fgets($this->stream);

        if ($line === false) {
            $timedOut = stream_get_meta_data($this->stream)['timed_out'] ?? false;

            throw new MailboxException($timedOut ? 'The mailbox did not answer in time.' : 'The connection to the mailbox was closed.');
        }

        return rtrim($line, "\r\n");
    }
}

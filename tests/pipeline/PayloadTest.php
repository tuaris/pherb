<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/system/bootstrap.inc.php';

/** Messages that arrive from NATS in pieces. */
final class PayloadTest extends TestCase
{
    /** Read two messages that a server sends in pieces. */
    private function receive(array $pieces): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
        $child = pcntl_fork();
        if ($child === 0) {
            $client = stream_socket_accept($server, 5);
            fwrite($client, "INFO {}\r\n");
            fgets($client);
            foreach ($pieces as $piece) {
                fwrite($client, $piece);
                usleep(50_000);
            }
            // Until the client closes the connection, then without the exit handlers of PHPUnit
            stream_get_contents($client);
            posix_kill(getmypid(), SIGKILL);
        }
        fclose($server);
        try {
            $client = new Basis\Nats\Client(new Basis\Nats\Configuration(['host' => '127.0.0.1', 'port' => $port, 'timeout' => 1, 'reconnect' => false]));
            $client->connection->setTimeout(1); // connects
            $read = fn () => $client->connection->getMessage(1);
            return [(string)$read()->payload, (string)$read()->payload];
        } finally {
            $client = $read = null;
            gc_collect_cycles();
            posix_kill($child, SIGKILL);
            pcntl_waitpid($child, $status);
        }
    }

    public function testPiecesAreJoined(): void
    {
        $long = str_repeat('0123456789', 3000);
        $wire = "MSG a 1 30000\r\n{$long}\r\nMSG a 1 1\r\n0\r\n";
        $this->assertSame([$long, '0'], $this->receive(str_split($wire, 9000)));
    }

    public function testIncompletePayloadIsAnError(): void
    {
        $this->expectExceptionMessage('Incomplete payload: 3/10 bytes');
        $this->receive(["MSG a 1 10\r\nabc"]);
    }
}

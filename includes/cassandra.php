<?php
/**
 * Cliente ligero en PHP puro para Apache Cassandra (CQL Binary Protocol v4)
 * Conecta directamente al contenedor Docker `node1eqa` en 127.0.0.1:9042.
 */

define('CASSANDRA_HOST', getenv('CASSANDRA_HOST') ?: '127.0.0.1');
define('CASSANDRA_PORT', (int)(getenv('CASSANDRA_PORT') ?: 9042));
define('CASSANDRA_KEYSPACE', 'ticketglobal');

class CassandraClient {
    private $sock = null;
    private int $stream = 1;
    private static ?self $instance = null;

    public static function getInstance(): self {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function connect(): void {
        if ($this->sock !== null && !feof($this->sock)) {
            return;
        }
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client(
            'tcp://' . CASSANDRA_HOST . ':' . CASSANDRA_PORT,
            $errno,
            $errstr,
            3.0
        );
        if (!$sock) {
            throw new RuntimeException("No se pudo conectar a Cassandra (node1eqa) en " . CASSANDRA_HOST . ":" . CASSANDRA_PORT . " - {$errstr} ({$errno})");
        }
        stream_set_timeout($sock, 5);
        $this->sock = $sock;

        // STARTUP frame: {"CQL_VERSION": "3.0.0"}
        $body = pack('n', 1)
            . $this->packString('CQL_VERSION')
            . $this->packString('3.0.0');
        $this->sendFrame(0x01, $body);
        $resp = $this->readFrame();
        if ($resp['opcode'] === 0x00) {
            $this->throwCqlError($resp['body']);
        }
        if ($resp['opcode'] !== 0x02) { // READY
            throw new RuntimeException("Respuesta inesperada en STARTUP de Cassandra: opcode {$resp['opcode']}");
        }
    }

    public function useKeyspace(string $keyspace = CASSANDRA_KEYSPACE): void {
        $this->query("USE {$keyspace}");
    }

    public function query(string $cql): array {
        $this->connect();
        // QUERY frame: [long string cql][short consistency=ONE(1)][byte flags=0]
        $body = pack('N', strlen($cql)) . $cql . pack('n', 0x0001) . chr(0x00);
        $this->sendFrame(0x07, $body);
        $resp = $this->readFrame();

        if ($resp['opcode'] === 0x00) {
            $this->throwCqlError($resp['body']);
        }
        if ($resp['opcode'] !== 0x08) { // RESULT
            return [];
        }
        return $this->parseResult($resp['body']);
    }

    public function isConnected(): bool {
        try {
            $this->connect();
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function quote(?string $val): string {
        if ($val === null) {
            return 'null';
        }
        return "'" . str_replace("'", "''", $val) . "'";
    }

    private function sendFrame(int $opcode, string $body): void {
        $stream = $this->stream++;
        if ($this->stream > 32000) {
            $this->stream = 1;
        }
        $header = pack('CCnN', 0x04, 0x00, $stream, $opcode) . pack('N', strlen($body));
        // Note: pack('CCnNC?'): version(1), flags(1), stream(2), opcode(1), length(4) = 9 bytes
        $header = pack('CCnCN', 0x04, 0x00, $stream, $opcode, strlen($body));
        $packet = $header . $body;
        $written = 0;
        $total = strlen($packet);
        while ($written < $total) {
            $n = fwrite($this->sock, substr($packet, $written));
            if ($n === false || $n === 0) {
                throw new RuntimeException('Error escribiendo frame CQL a Cassandra.');
            }
            $written += $n;
        }
    }

    private function readExact(int $len): string {
        $buf = '';
        while (strlen($buf) < $len) {
            $chunk = fread($this->sock, $len - strlen($buf));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('Conexión cerrada o timeout leyendo de Cassandra.');
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    private function readFrame(): array {
        $hdr = $this->readExact(9);
        $meta = unpack('Cversion/Cflags/nstream/Copcode/Nlength', $hdr);
        $body = $meta['length'] > 0 ? $this->readExact($meta['length']) : '';
        return [
            'opcode' => $meta['opcode'],
            'body' => $body
        ];
    }

    private function throwCqlError(string $body): void {
        $offset = 0;
        $code = $this->readInt32($body, $offset);
        $msg = $this->readString($body, $offset);
        throw new RuntimeException("CQL Error [{$code}]: {$msg}");
    }

    private function parseResult(string $body): array {
        $offset = 0;
        $kind = $this->readInt32($body, $offset);
        if ($kind !== 0x0002) { // Not ROWS
            return [];
        }

        $flags = $this->readInt32($body, $offset);
        $colCount = $this->readInt32($body, $offset);
        $globalSpec = ($flags & 0x0001) !== 0;

        if ($globalSpec) {
            $this->readString($body, $offset); // keyspace
            $this->readString($body, $offset); // table
        }

        $columns = [];
        for ($i = 0; $i < $colCount; $i++) {
            if (!$globalSpec) {
                $this->readString($body, $offset); // keyspace
                $this->readString($body, $offset); // table
            }
            $name = $this->readString($body, $offset);
            $typeId = $this->readUInt16($body, $offset);
            if ($typeId === 0x0000) {
                $this->readString($body, $offset); // custom class
            } elseif ($typeId === 0x0020 || $typeId === 0x0022) {
                $this->readUInt16($body, $offset); // list/set element type
            } elseif ($typeId === 0x0021) {
                $this->readUInt16($body, $offset); // map key
                $this->readUInt16($body, $offset); // map val
            }
            $columns[] = ['name' => $name, 'type' => $typeId];
        }

        $rowCount = $this->readInt32($body, $offset);
        $rows = [];
        for ($r = 0; $r < $rowCount; $r++) {
            $row = [];
            foreach ($columns as $col) {
                $len = $this->readInt32($body, $offset);
                if ($len < 0) {
                    $row[$col['name']] = null;
                    continue;
                }
                $raw = substr($body, $offset, $len);
                $offset += $len;
                $row[$col['name']] = $this->decodeValue($raw, $col['type']);
            }
            $rows[] = $row;
        }
        return $rows;
    }

    private function decodeValue(string $raw, int $typeId) {
        switch ($typeId) {
            case 0x0009: // int
                $v = unpack('N', $raw)[1];
                return ($v >= 0x80000000) ? $v - 0x100000000 : $v;
            case 0x0002: // bigint
            case 0x000B: // timestamp
                return unpack('J', $raw)[1];
            case 0x0007: // double
                return unpack('E', $raw)[1];
            case 0x0008: // float
                return unpack('G', $raw)[1];
            case 0x0004: // boolean
                return ord($raw) !== 0;
            default: // text, varchar, ascii
                return $raw;
        }
    }

    private function packString(string $s): string {
        return pack('n', strlen($s)) . $s;
    }

    private function readInt32(string $buf, int &$offset): int {
        $v = unpack('N', substr($buf, $offset, 4))[1];
        $offset += 4;
        return ($v >= 0x80000000) ? $v - 0x100000000 : $v;
    }

    private function readUInt16(string $buf, int &$offset): int {
        $v = unpack('n', substr($buf, $offset, 2))[1];
        $offset += 2;
        return $v;
    }

    private function readString(string $buf, int &$offset): string {
        $len = $this->readUInt16($buf, $offset);
        $s = substr($buf, $offset, $len);
        $offset += $len;
        return $s;
    }
}

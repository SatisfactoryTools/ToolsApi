<?php declare(strict_types = 1);

namespace greeny\SatisfactoryTools\Api\Model\Services\MapPhoto;

use RuntimeException;

/**
 * Reads a PMTiles v3 archive front to back in one pass, so a URL can be read straight from the network:
 * the header, directories and metadata come first in a clustered archive, then the tile data.
 */
class PmTilesReader
{

	private const int HEADER_LENGTH = 127;

	private const int COMPRESSION_NONE = 1;

	private const int COMPRESSION_GZIP = 2;

	/** @var resource */
	private $stream;

	private int $position = 0;

	private string $front;

	/** @var array<string, int> */
	private array $header;

	/** @var array<string, mixed> */
	private array $metadata;

	public function __construct(string $source)
	{
		$stream = @fopen($source, 'rb'); // @ intentional
		if ($stream === false) {
			throw new RuntimeException(sprintf('Could not open %s.', $source));
		}
		$this->stream = $stream;

		$this->header = $this->parseHeader($this->read(self::HEADER_LENGTH));
		$header = $this->header;
		if ($header['clustered'] !== 1) {
			throw new RuntimeException('Only clustered archives can be read in one pass.');
		}
		if ($header['rootOffset'] < self::HEADER_LENGTH || $header['metadataOffset'] < $header['rootOffset']
			|| $header['leafOffset'] < $header['metadataOffset'] || $header['dataOffset'] < $header['leafOffset'] + $header['leafLength']) {
			throw new RuntimeException('The archive does not keep its directories before the tile data.');
		}
		$this->front = str_repeat("\0", self::HEADER_LENGTH) . $this->read($header['dataOffset'] - self::HEADER_LENGTH);

		$metadata = json_decode($this->section($header['metadataOffset'], $header['metadataLength']), true);
		if (!is_array($metadata)) {
			throw new RuntimeException('The archive metadata is not a JSON object.');
		}
		$this->metadata = $metadata;
	}

	public function __destruct()
	{
		fclose($this->stream);
	}

	/** @return array<string, int> */
	public function header(): array
	{
		return $this->header;
	}

	/** @return array<string, mixed> */
	public function metadata(): array
	{
		return $this->metadata;
	}

	/** Everything that decides the archive's contents: the directories list every tile's offset and length. */
	public function fingerprint(): string
	{
		return hash('sha256', substr($this->front, self::HEADER_LENGTH));
	}

	/**
	 * Calls $tile once per tile position, in data order; positions sharing one blob get it one after another.
	 *
	 * @param callable(int $z, int $x, int $y, string $data): void $tile
	 */
	public function eachTile(callable $tile): void
	{
		/** @var array<int, array{int, list<int>}> $blobs offset => [length, tile ids] */
		$blobs = [];
		$this->collect($this->header['rootOffset'], $this->header['rootLength'], $blobs);
		ksort($blobs);

		$dataOffset = $this->header['dataOffset'];
		foreach ($blobs as $offset => [$length, $tileIds]) {
			$this->skipTo($dataOffset + $offset);
			$data = $this->read($length);
			foreach ($tileIds as $tileId) {
				[$z, $x, $y] = HilbertTileId::toZxy($tileId);
				$tile($z, $x, $y, $data);
			}
		}
	}

	/** @param array<int, array{int, list<int>}> $blobs */
	private function collect(int $offset, int $length, array &$blobs): void
	{
		foreach ($this->parseDirectory($this->section($offset, $length)) as [$tileId, $runLength, $entryLength, $entryOffset]) {
			if ($runLength === 0) {
				$this->collect($this->header['leafOffset'] + $entryOffset, $entryLength, $blobs);
				continue;
			}
			$blobs[$entryOffset] ??= [$entryLength, []];
			for ($i = 0; $i < $runLength; $i++) {
				$blobs[$entryOffset][1][] = $tileId + $i;
			}
		}
	}

	/** @return list<array{int, int, int, int}> [tile id, run length, length, offset] */
	private function parseDirectory(string $bytes): array
	{
		$cursor = 0;
		$count = $this->varint($bytes, $cursor);
		$tileIds = [];
		$last = 0;
		for ($i = 0; $i < $count; $i++) {
			$last += $this->varint($bytes, $cursor);
			$tileIds[] = $last;
		}
		$runLengths = [];
		for ($i = 0; $i < $count; $i++) {
			$runLengths[] = $this->varint($bytes, $cursor);
		}
		$lengths = [];
		for ($i = 0; $i < $count; $i++) {
			$lengths[] = $this->varint($bytes, $cursor);
		}
		$entries = [];
		for ($i = 0; $i < $count; $i++) {
			$value = $this->varint($bytes, $cursor);
			$offset = $value === 0 && $i > 0 ? $entries[$i - 1][3] + $entries[$i - 1][2] : $value - 1;
			$entries[] = [$tileIds[$i], $runLengths[$i], $lengths[$i], $offset];
		}
		return $entries;
	}

	private function varint(string $bytes, int &$cursor): int
	{
		$value = 0;
		$shift = 0;
		do {
			if ($cursor >= strlen($bytes)) {
				throw new RuntimeException('A directory ends in the middle of a number.');
			}
			$byte = ord($bytes[$cursor++]);
			$value |= ($byte & 0x7f) << $shift;
			$shift += 7;
		} while (($byte & 0x80) !== 0);
		return $value;
	}

	private function section(int $offset, int $length): string
	{
		$bytes = substr($this->front, $offset, $length);
		return match ($this->header['internalCompression']) {
			self::COMPRESSION_NONE => $bytes,
			self::COMPRESSION_GZIP => gzdecode($bytes) ?: throw new RuntimeException('A directory could not be decompressed.'),
			default => throw new RuntimeException('Unsupported directory compression.'),
		};
	}

	/** @return array<string, int> */
	private function parseHeader(string $bytes): array
	{
		if (substr($bytes, 0, 7) !== 'PMTiles' || ord($bytes[7]) !== 3) {
			throw new RuntimeException('Not a PMTiles v3 archive.');
		}
		/** @var array<string, int> $values */
		$values = unpack('Proot/Prootlen/Pmeta/Pmetalen/Pleaf/Pleaflen/Pdata/Pdatalen', $bytes, 8);
		return [
			'rootOffset' => $values['root'],
			'rootLength' => $values['rootlen'],
			'metadataOffset' => $values['meta'],
			'metadataLength' => $values['metalen'],
			'leafOffset' => $values['leaf'],
			'leafLength' => $values['leaflen'],
			'dataOffset' => $values['data'],
			'clustered' => ord($bytes[96]),
			'internalCompression' => ord($bytes[97]),
			'tileCompression' => ord($bytes[98]),
			'tileType' => ord($bytes[99]),
			'minZoom' => ord($bytes[100]),
			'maxZoom' => ord($bytes[101]),
		];
	}

	private function skipTo(int $offset): void
	{
		if ($offset < $this->position) {
			throw new RuntimeException('The tile data is not in order.');
		}
		while ($this->position < $offset) {
			$this->read(min(1 << 20, $offset - $this->position));
		}
	}

	private function read(int $length): string
	{
		$bytes = '';
		while (strlen($bytes) < $length) {
			$chunk = fread($this->stream, $length - strlen($bytes));
			if ($chunk === false || ($chunk === '' && feof($this->stream))) {
				throw new RuntimeException(sprintf('The archive ended early, at byte %d.', $this->position + strlen($bytes)));
			}
			$bytes .= $chunk;
		}
		$this->position += $length;
		return $bytes;
	}

}

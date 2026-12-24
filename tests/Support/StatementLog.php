<?php
/**
 * Bir akışın veritabanı izi: adlı kilitler, işlem sınırları ve rezervasyon, doluluk, olay tablolarına giden her ifade, sırayla.
 *
 * İz koşudan koşuya değişmez: tablo öneki, kimlikler, özetler ve kayıt anında üretilen zamanlar yer tutucu olur
 * (`<reservation1>`, `<time2>`). Aynı değer akış boyunca aynı yer tutucudur; randevu saatleri okunur kalır.
 *
 * Akış başlamadan var olan satırlar numarasını `start()` anında, randevu sırasıyla alır. Yalnız ifadelerdeki ilk görünüşe
 * bakılsaydı iki satırı ters sırada kilitleyen kod da aynı izi verirdi: ters gelen satır yine "1" olurdu.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Support;

final class StatementLog {

	/**
	 * Kayıttan sonra eklenmesine izin verilen okumalar (normalleştirilmiş ifadeye uygulanan düzenli ifadeler). Yalnız düz SELECT
	 * eşleşir; kilit, yazma ve `FOR UPDATE` hiçbir zaman. Her girdi, nedenini söyleyen bir yorum taşır.
	 *
	 * @var list<string>
	 */
	public const ALLOWED_READS = array();

	/** Kimlik sütunu → yer tutucu adı. `id` satırın tablosuna göre adlandırılır. */
	private const ID_COLUMNS = array(
		'reservation_id' => 'reservation',
		'product_id'     => 'product',
		'variation_id'   => 'variation',
		'order_id'       => 'order',
		'order_item_id'  => 'item',
	);

	/** Tablo → `id` sütununun yer tutucu adı. */
	private const TABLES = array(
		'reservations' => 'reservation',
		'occupancy'    => 'unit',
		'events'       => 'event',
	);

	/**
	 * Ham ifadeler.
	 *
	 * @var list<string>
	 */
	private array $raw = array();

	/**
	 * Yer tutucular: ad → değer → sıra.
	 *
	 * @var array<string,array<string,int>>
	 */
	private array $names = array();

	/**
	 * Kurucu.
	 *
	 * @param string $prefix            Tablo öneki.
	 * @param string $appointments_from Y-m-d: bu günden önceki zamanlar randevu değil, kayıt anında üretilmiştir.
	 */
	public function __construct( private string $prefix, private string $appointments_from ) {}

	/** Dinlemeye başlar. */
	public function start(): void {
		global $wpdb;
		$rows        = $wpdb->get_results( "SELECT id AS reservation_id, product_id, variation_id, order_id, order_item_id FROM {$this->prefix}mhmappt_reservations ORDER BY starts_at, id", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test; tablo adı önek + sabit ad.
		$this->raw   = array();
		$this->names = array();
		foreach ( $rows as $row ) {
			$this->know( $row );
		}
		add_filter( 'query', array( $this, 'listen' ), PHP_INT_MAX );
	}

	/**
	 * Dinlemeyi bitirir.
	 *
	 * @return list<string> Normalleştirilmiş iz.
	 */
	public function stop(): array {
		remove_filter( 'query', array( $this, 'listen' ), PHP_INT_MAX );
		return $this->lines();
	}

	/**
	 * Satırın kimliklerine, ifadelerde görünmeden önce numara verir.
	 *
	 * @param array<string,string|int|null> $row Kimlik sütunu → değer.
	 */
	public function know( array $row ): void {
		foreach ( $row as $column => $id ) {
			$this->id( self::ID_COLUMNS[ $column ], (string) $id );
		}
	}

	/**
	 * `query` süzgeci: ifadeyi not eder, değiştirmez.
	 *
	 * @param string $query İfade.
	 */
	public function listen( $query ): string {
		$this->raw[] = (string) $query;
		return (string) $query;
	}

	/**
	 * Toplanan ifadelerin izi.
	 *
	 * @return list<string>
	 */
	public function lines(): array {
		$out = array();
		foreach ( $this->raw as $query ) {
			$query = trim( (string) preg_replace( '/\s+/', ' ', $GLOBALS['wpdb']->remove_placeholder_escape( $query ) ) );
			if ( preg_match_all( "/\\b(GET_LOCK|RELEASE_LOCK|RELEASE_ALL_LOCKS)\\s*\\((?:\\s*'([^']*)')?/i", $query, $locks, PREG_SET_ORDER ) ) {
				foreach ( $locks as $lock ) { // Bekleme süresi yazılmaz.
					$out[] = trim( strtoupper( $lock[1] ) . ' ' . $this->values( $lock[2] ?? '' ) );
				}
			} elseif ( preg_match( '/^(START TRANSACTION|BEGIN|COMMIT|ROLLBACK|SAVEPOINT|RELEASE SAVEPOINT)\b/i', $query ) ) {
				$out[] = $query;
			} elseif ( $this->touches_tables( $query ) ) {
				$out[] = $this->statement( $query );
			}
		}
		return $out;
	}

	/**
	 * Kayıtla karşılaştırır. İzinli okumalar yalnız yeni izden çıkarılır; kalan her satır sırasıyla aynı olmalıdır.
	 *
	 * @param string[]      $expected Kayıt.
	 * @param string[]      $actual   Yeni iz.
	 * @param string[]|null $allowed  İzinli okumalar (null = `ALLOWED_READS`).
	 * @return string Boş = aynı; değilse ilk farkın yeri ve çevresi.
	 */
	public static function compare( array $expected, array $actual, ?array $allowed = null ): string {
		$allowed = $allowed ?? self::ALLOWED_READS;
		$actual  = array_values( array_filter( $actual, static fn( string $line ): bool => ! self::is_allowed_read( $line, $allowed ) ) );
		if ( $expected === $actual ) {
			return '';
		}
		$at = 0;
		while ( isset( $expected[ $at ], $actual[ $at ] ) && $expected[ $at ] === $actual[ $at ] ) {
			++$at;
		}
		$show = static fn( array $lines ): string => implode( "\n", array_map( static fn( string $l ): string => '    ' . $l, $lines ) );
		return sprintf(
			"satır %d (kayıtta %d, yeni izde %d satır)\n  öncesi:\n%s\n  kayıt:\n%s\n  yeni:\n%s",
			$at + 1,
			count( $expected ),
			count( $actual ),
			$show( array_slice( $expected, max( 0, $at - 2 ), min( 2, $at ) ) ),
			$show( array_slice( $expected, $at, 3 ) ),
			$show( array_slice( $actual, $at, 3 ) )
		);
	}

	/**
	 * İzinli düz okuma mı.
	 *
	 * @param string   $line    Normalleştirilmiş satır.
	 * @param string[] $allowed Düzenli ifadeler.
	 */
	private static function is_allowed_read( string $line, array $allowed ): bool {
		if ( ! preg_match( '/^SELECT\b/i', $line ) || preg_match( '/\b(FOR UPDATE|FOR SHARE|LOCK IN SHARE MODE)\b/i', $line ) ) {
			return false;
		}
		foreach ( $allowed as $pattern ) {
			if ( preg_match( $pattern, $line ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * İfade üç tablodan birine dokunuyor mu. `SHOW` sayılmaz: wpdb sütun bilgisini süreç başına bir kez okur, iz o testten önce
	 * neyin koştuğuna bağlı olurdu.
	 *
	 * @param string $query İfade.
	 */
	private function touches_tables( string $query ): bool {
		return ! preg_match( '/^SHOW\b/i', $query ) && preg_match( '/\b' . preg_quote( $this->prefix, '/' ) . 'mhmappt_(' . implode( '|', array_keys( self::TABLES ) ) . ')\b/', $query );
	}

	/**
	 * Tek ifadenin izi.
	 *
	 * @param string $query İfade.
	 * @throws \RuntimeException `INSERT` ayrıştırılamadı.
	 */
	private function statement( string $query ): string {
		// `INSERT … (sütunlar) VALUES (değerler)`: değerin ne olduğunu sütunu söyler.
		if ( preg_match( '/^(INSERT INTO `?\w+`? \()([^)]*)(\) VALUES \()(.*)(\))$/i', $query, $m ) ) {
			$columns = array_map( static fn( string $c ): string => trim( $c, '` ' ), explode( ',', $m[2] ) );
			preg_match_all( "/'(?:[^'\\\\]|\\\\.)*'|[^,\\s]+/", $m[4], $values );
			if ( count( $columns ) !== count( $values[0] ) ) {
				throw new \RuntimeException( esc_html( "Sütun ve değer sayısı farklı: {$query}" ) );
			}
			foreach ( $columns as $i => $column ) {
				$values[0][ $i ] = $this->column_value( $column, $values[0][ $i ] );
			}
			return $this->values( $m[1] . $m[2] . $m[3] . implode( ', ', $values[0] ) . $m[5] );
		}
		preg_match( '/mhmappt_(' . implode( '|', array_keys( self::TABLES ) ) . ')\b/', $query, $table );
		$ids     = self::ID_COLUMNS + array( 'id' => self::TABLES[ $table[1] ] );
		$columns = implode( '|', array_keys( $ids ) );
		$number  = fn( array $m ): string => preg_replace_callback( '/\d+/', fn( array $n ): string => $this->id( $ids[ $m[2] ], $n[0] ), $m[3] );
		$query   = preg_replace_callback( "/(\\b($columns)`? ?(?:=|<>|!=|<=|>=|<|>) ?)('?\\d+'?)/", static fn( array $m ): string => $m[1] . $number( $m ), $query );
		$query   = preg_replace_callback( "/(\\b($columns)`? (?:NOT )?IN ?)(\\([\\d', ]+\\))/", static fn( array $m ): string => $m[1] . $number( $m ), $query );
		$query   = preg_replace_callback( "/(\\bFIND_IN_SET\\((?:\\w+\\.)?($columns), ?)('[\\d,]+')/", static fn( array $m ): string => $m[1] . $number( $m ), $query );
		return $this->values( $query );
	}

	/**
	 * `INSERT` değerinin izi.
	 *
	 * @param string $column Sütun.
	 * @param string $value  SQL değeri.
	 */
	private function column_value( string $column, string $value ): string {
		$kind = 'actor' === $column ? 'user' : ( self::ID_COLUMNS[ $column ] ?? null );
		return null === $kind ? $value : (string) preg_replace_callback( "/^('?)(\\d+)('?)$/", fn( array $m ): string => $m[1] . $this->id( $kind, $m[2] ) . $m[3], $value );
	}

	/**
	 * Sütundan bağımsız değerler: önek, kilit adındaki sipariş, özetler, üretilen zamanlar.
	 *
	 * @param string $text Metin.
	 */
	private function values( string $text ): string {
		$text = str_replace( array( $this->prefix . 'mhmappt_', $this->prefix . 'mhmtemzilo_' ), array( '{prefix}mhmappt_', '{prefix}mhmtemzilo_' ), $text );
		$text = preg_replace_callback( '/(mhmtemzilo_(?:order|mail)_)(\d+)/', fn( array $m ): string => $m[1] . $this->id( 'order', $m[2] ), $text );
		$text = preg_replace_callback( '/(?<![0-9a-f])[0-9a-f]{32}(?![0-9a-f])/', fn( array $m ): string => $this->name( 'hash', $m[0] ), $text );
		return (string) preg_replace_callback(
			'/\b\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}\b/',
			fn( array $m ): string => $m[0] >= $this->appointments_from ? $m[0] : $this->name( 'time', str_replace( 'T', ' ', $m[0] ) ),
			$text
		);
	}

	/**
	 * Kimliğin yer tutucusu; 0 ve boş "yok" demektir, olduğu gibi kalır.
	 *
	 * @param string $kind Ad.
	 * @param string $id   Kimlik.
	 */
	private function id( string $kind, string $id ): string {
		return 0 === (int) $id ? $id : $this->name( $kind, $id );
	}

	/**
	 * Değerin yer tutucusu, ilk görünüş sırasıyla.
	 *
	 * @param string $kind  Ad.
	 * @param string $value Değer.
	 */
	private function name( string $kind, string $value ): string {
		$this->names[ $kind ][ $value ] = $this->names[ $kind ][ $value ] ?? count( $this->names[ $kind ] ?? array() ) + 1;
		return '<' . $kind . $this->names[ $kind ][ $value ] . '>';
	}
}

<?php
/**
 * İndirilen dosya gövdesi (CSV dışa aktarımı, `.ics` takvim dosyası) yanıt akışına yazılır.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Gövde HTML değil, `Content-Disposition: attachment` + `X-Content-Type-Options: nosniff` ile inen ham dosyadır
 * (`text/csv`, `text/calendar`). Kaçış biçime göre gövde kurulurken yapılır: CSV hücreleri `Csv::cell` (formül
 * koruması), takvim metni `Ics::build` (RFC 5545 metin kaçışı). `esc_html()` bu dosyaları bozar; `echo $var` ise
 * hangi HTML kaçışının geçerli olduğunu sordurur, oysa yanıt HTML değildir. Bu yüzden baytlar `php://output`'a
 * (HTTP yanıt gövdesi, dosya değil) yazılır; WPCS bu akışı `AlternativeFunctions` denetiminde açıkça muaf tutar.
 * Rentiva emsali: `DatabaseCleanupPage::send_download_body()`, `CustomerExporter::handle()`.
 */
final class Download {

	/**
	 * Hazırlanmış dosya gövdesini olduğu gibi yanıt akışına yazar.
	 *
	 * @param string $bytes Ham gövde (biçime göre kaçışlanmış).
	 */
	public static function send( string $bytes ): void {
		file_put_contents( 'php://output', $bytes );
	}
}

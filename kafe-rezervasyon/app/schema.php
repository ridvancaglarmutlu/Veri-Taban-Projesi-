<?php
/**
 * =====================================================================
 *  KAFE MASA REZERVASYON SISTEMI - EKSIK SEMA NESNELERI
 * ---------------------------------------------------------------------
 *  phpMyAdmin import bazen database.sql'in SONUNDAKI view'i atlar
 *  (bolum 7 "opsiyonel" diye isaretli). Dashboard o zaman
 *  SQLSTATE[42S02] 1146 ile coker: MySQL VIEW eksigini de
 *  "Table '...gunluk_ozet' doesn't exist" diye yazar (v_ on eki
 *  hata metninde dusebilir / eski kopya FROM gunluk_ozet kullanir).
 *
 *  Bu sinif bootstrap'ta bir kez CREATE OR REPLACE eder; tanim
 *  database.sql bolum 7 ile aynidir (yedek: asagidaki sabit).
 *  Tam reimport gerekmez. rezervasyonlar tablosu yoksa VIEW
 *  kurulamaz; o zaman hata yutulur, admin/index.php mesaj gosterir.
 * =====================================================================
 */

if (!defined('APP_INIT')) {
    http_response_code(403);
    die('Doğrudan erişim engellendi.');
}

final class Sema
{
    /**
     * database.sql bolum 7 ile birebir ayni (dosya okunamazsa yedek).
     */
    private const GUNLUK_OZET_VIEW_SQL = <<<'SQL'
CREATE OR REPLACE VIEW `v_gunluk_ozet` AS
SELECT
    r.`tarih`,
    COUNT(*)                                                   AS toplam_rezervasyon,
    SUM(CASE WHEN r.`durum` = 'onaylandi'  THEN 1 ELSE 0 END)  AS onayli_sayisi,
    SUM(CASE WHEN r.`durum` = 'iptal'      THEN 1 ELSE 0 END)  AS iptal_sayisi,
    SUM(CASE WHEN r.`durum` = 'tamamlandi' THEN 1 ELSE 0 END)  AS tamamlanan_sayisi,
    SUM(CASE WHEN r.`durum` = 'onaylandi' THEN r.`kisi_sayisi` ELSE 0 END) AS onayli_misafir
FROM `rezervasyonlar` r
GROUP BY r.`tarih`
SQL;

    public static function eksikleriTamamla(): void
    {
        static $bitti = false;
        if ($bitti) {
            return;
        }
        $bitti = true;

        try {
            self::gunlukOzetViewKur();
        } catch (Throwable $e) {
            error_log('[Sema] eksik nesne tamamlanamadi: ' . $e->getMessage());
        }
    }

    /**
     * VIEW v_gunluk_ozet + eski ad icin alias VIEW gunluk_ozet.
     * PDOException yukari cikar (dashboard yakalar).
     */
    public static function gunlukOzetViewKur(): void
    {
        Database::baglanti()->exec(self::viewSql());
        Database::baglanti()->exec(
            'CREATE OR REPLACE VIEW `gunluk_ozet` AS SELECT * FROM `v_gunluk_ozet`'
        );
    }

    /**
     * Once database.sql'deki CREATE OR REPLACE VIEW; yoksa gomulu kopya.
     */
    private static function viewSql(): string
    {
        $yol = APP_KOK . '/database.sql';
        if (is_file($yol)) {
            $metin = (string) file_get_contents($yol);
            if (
                preg_match(
                    '/CREATE OR REPLACE VIEW `v_gunluk_ozet` AS\s+SELECT.*?GROUP BY r\.`tarih`;/is',
                    $metin,
                    $eslesme
                ) === 1
            ) {
                return rtrim($eslesme[0], " \t\n\r;");
            }
        }

        return self::GUNLUK_OZET_VIEW_SQL;
    }
}

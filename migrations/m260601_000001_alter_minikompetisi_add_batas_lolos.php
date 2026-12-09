<?php

use yii\db\Migration;

/**
 * Tambah kolom batas_lolos ke tabel minikompetisi.
 * Kolom ini digunakan pada metode evaluasi Kualitas & Harga (metode = 2).
 * Vendor yang skor kualitasnya <= batas_lolos langsung dinyatakan tidak lolos
 * dan tidak masuk dalam perhitungan ranking.
 * Default NULL berarti fitur ini tidak aktif (tidak ada batas minimum).
 */
class m260601_000001_alter_minikompetisi_add_batas_lolos extends Migration
{
    public function safeUp()
    {
        $this->addColumn(
            '{{%minikompetisi}}',
            'batas_lolos',
            $this->decimal(5, 2)->null()->defaultValue(null)->after('bobot_harga')
        );
    }

    public function safeDown()
    {
        $this->dropColumn('{{%minikompetisi}}', 'batas_lolos');
    }
}

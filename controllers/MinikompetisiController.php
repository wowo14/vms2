<?php

namespace app\controllers;

use Yii;
use app\models\Minikompetisi;
use app\models\MinikompetisiSearch;
use app\models\MinikompetisiItem;
use app\models\MinikompetisiVendor;
use app\models\MinikompetisiPenawaran;
use app\models\MinikompetisiPenawaranItem;
use app\models\MinikompetisiTrialQuestion;
use app\models\MinikompetisiTrialAnswer;
use app\models\QuotationVersion;
use app\models\QuotationItem;
use app\models\PricingDataset;
use app\models\PriceAnalyticsSummary;
use app\models\VendorPriceIndex;
use app\models\ProductCatalog;
use app\models\ProductAlias;
use app\services\QuotationVersionService;
use app\services\PricingDatasetService;
use app\services\ProductNormalizerService;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\filters\VerbFilter;
use yii\web\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\IOFactory;
use kartik\mpdf\Pdf;

class MinikompetisiController extends Controller
{
    public function behaviors()
    {
        return [
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'delete'        => ['POST'],
                    'delete-item'   => ['POST'],
                    'delete-vendor' => ['POST'],
                ],
            ],
        ];
    }

    public function actionIndex()
    {
        $searchModel = new MinikompetisiSearch();
        $dataProvider = $searchModel->search(Yii::$app->request->queryParams);

        return $this->render('index', [
            'searchModel' => $searchModel,
            'dataProvider' => $dataProvider,
        ]);
    }

    public function actionView($id)
    {
        $model = $this->findModel($id);
        $items = $model->minikompetisiItems;
        $vendors = $model->minikompetisiVendors;
        $penawarans = $model->minikompetisiPenawarans;

        // Ranking
        if (!empty($penawarans)) {
            usort($penawarans, function ($a, $b) {
                return $b->total_skor_akhir <=> $a->total_skor_akhir;
            });
        }

        return $this->render('view', [
            'model' => $model,
            'items' => $items,
            'vendors' => $vendors,
            'penawarans' => $penawarans,
        ]);
    }

    public function actionCreate()
    {
        $model = new Minikompetisi();

        if ($model->load(Yii::$app->request->post())) {
            $model->created_at = date('Y-m-d H:i:s');
            // user id might not be available if not logged in but assumed logged in
            $model->created_by = Yii::$app->user->id ?? 1;

            if ($model->save()) {
                // handle items
                $items = Yii::$app->request->post('MinikompetisiItem', []);
                foreach ($items as $itemData) {
                    if (!empty($itemData['nama_produk'])) {
                        $item = new MinikompetisiItem();
                        $item->minikompetisi_id = $model->id;
                        $item->nama_produk = $itemData['nama_produk'];
                        $item->qty = $itemData['qty'];
                        $item->satuan = $itemData['satuan'];
                        $item->harga_hps = str_replace(',', '', $itemData['harga_hps']);
                        $item->harga_existing = str_replace(',', '', $itemData['harga_existing']);
                        $item->link_katalog = $itemData['link_katalog'] ?? null;
                        $item->save();
                    }
                }

                // handle vendors
                $vendors = Yii::$app->request->post('MinikompetisiVendor', []);
                foreach ($vendors as $vendorData) {
                    if (!empty($vendorData['nama_vendor'])) {
                        $vendor = new MinikompetisiVendor();
                        $vendor->minikompetisi_id = $model->id;
                        $vendor->nama_vendor = $vendorData['nama_vendor'];
                        $vendor->email_vendor = $vendorData['email_vendor'];
                        $vendor->save();
                    }
                }

                Yii::$app->session->setFlash('success', 'Minikompetisi berhasil dibuat.');
                return $this->redirect(['view', 'id' => $model->id]);
            }
        }

        return $this->render('create', [
            'model' => $model,
        ]);
    }

    public function actionUpdate($id)
    {
        $model = $this->findModel($id);

        if ($model->load(Yii::$app->request->post())) {
            $model->updated_at = date('Y-m-d H:i:s');
            if ($model->save()) {
                $transaction = Yii::$app->db->beginTransaction();
                try {
                    // ── Handle items: upsert saja, tidak ada delete ──
                    // Item yang tidak ada di form dibiarkan apa adanya.
                    $items = Yii::$app->request->post('MinikompetisiItem', []);
                    foreach ($items as $itemData) {
                        if (empty($itemData['nama_produk'])) continue;

                        $item = (!empty($itemData['id']))
                            ? (MinikompetisiItem::findOne($itemData['id']) ?? new MinikompetisiItem())
                            : new MinikompetisiItem();

                        $item->minikompetisi_id = $model->id;
                        $item->nama_produk      = $itemData['nama_produk'];
                        $item->qty              = $itemData['qty'];
                        $item->satuan           = $itemData['satuan'];
                        $item->harga_hps        = str_replace(',', '', $itemData['harga_hps']      ?? 0);
                        $item->harga_existing   = str_replace(',', '', $itemData['harga_existing'] ?? 0);
                        $item->link_katalog     = $itemData['link_katalog'] ?? null;
                        $item->save();
                    }

                    // ── Handle vendors: upsert saja, tidak ada delete ──
                    // Vendor yang tidak ada di form dibiarkan — penawaran yang sudah masuk tetap aman.
                    $vendors = Yii::$app->request->post('MinikompetisiVendor', []);
                    foreach ($vendors as $vendorData) {
                        if (empty($vendorData['nama_vendor'])) continue;

                        $vendor = (!empty($vendorData['id']))
                            ? (MinikompetisiVendor::findOne($vendorData['id']) ?? new MinikompetisiVendor())
                            : new MinikompetisiVendor();

                        $vendor->minikompetisi_id = $model->id;
                        $vendor->nama_vendor      = $vendorData['nama_vendor'];
                        $vendor->email_vendor     = $vendorData['email_vendor'];
                        $vendor->save();
                    }

                    // ── Recalculate ranking ──
                    // Diperlukan karena metode, bobot, atau batas_lolos mungkin berubah.
                    $model->refresh();
                    if (!empty($model->minikompetisiPenawarans)) {
                        $this->calculateRanking($model);
                    }

                    $transaction->commit();
                    Yii::$app->session->setFlash('success', 'Minikompetisi berhasil diupdate.');
                    return $this->redirect(['view', 'id' => $model->id]);

                } catch (\Exception $e) {
                    $transaction->rollBack();
                    Yii::$app->session->setFlash('error', 'Gagal menyimpan: ' . $e->getMessage());
                }
            }
        }

        return $this->render('update', [
            'model' => $model,
        ]);
    }

    public function actionDelete($id)
    {
        $this->findModel($id)->delete();
        Yii::$app->session->setFlash('success', 'Data berhasil dihapus.');
        return $this->redirect(['index']);
    }

    /**
     * Hapus satu item produk secara eksplisit.
     * Jika item masih ada penawaran yang masuk, tidak bisa dihapus.
     */
    public function actionDeleteItem()
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $id   = (int) Yii::$app->request->post('id');
        $item = MinikompetisiItem::findOne($id);
        if (!$item) {
            return ['success' => false, 'message' => 'Item tidak ditemukan.'];
        }

        $mkId = $item->minikompetisi_id;

        // Cek apakah ada penawaran yang sudah masuk untuk item ini
        $adaPenawaran = MinikompetisiPenawaranItem::find()
            ->where(['item_id' => $id])
            ->andWhere(['>', 'harga_penawaran', 0])
            ->exists();

        if ($adaPenawaran) {
            return [
                'success' => false,
                'message' => 'Item tidak bisa dihapus karena sudah ada penawaran masuk dari vendor. Hapus penawaran terkait terlebih dahulu.',
            ];
        }

        // Aman dihapus — hapus penawaran_item kosong (harga=0) jika ada, lalu item
        MinikompetisiPenawaranItem::deleteAll(['item_id' => $id]);
        $item->delete();

        return ['success' => true, 'message' => 'Item berhasil dihapus.', 'minikompetisi_id' => $mkId];
    }

    /**
     * Hapus satu vendor secara eksplisit.
     * Jika vendor sudah pernah memasukkan penawaran, tidak bisa dihapus — harus melalui konfirmasi paksa.
     */
    public function actionDeleteVendor()
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $id     = (int) Yii::$app->request->post('id');
        $vendor = MinikompetisiVendor::findOne($id);
        if (!$vendor) {
            return ['success' => false, 'message' => 'Vendor tidak ditemukan.'];
        }

        $mkId  = $vendor->minikompetisi_id;
        $force = (bool) Yii::$app->request->post('force', false);

        // Cek apakah vendor sudah punya penawaran
        $adaPenawaran = MinikompetisiPenawaran::find()
            ->where(['minikompetisi_id' => $mkId, 'vendor_id' => $id])
            ->exists();

        if ($adaPenawaran && !$force) {
            return [
                'success'      => false,
                'has_penawaran' => true,
                'message'      => 'Vendor ini sudah memiliki data penawaran. Hapus beserta semua penawaran?',
            ];
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            if ($adaPenawaran) {
                // Hapus semua data turunan vendor ini
                $penawarans = MinikompetisiPenawaran::find()
                    ->where(['minikompetisi_id' => $mkId, 'vendor_id' => $id])
                    ->all();
                foreach ($penawarans as $pen) {
                    MinikompetisiPenawaranItem::deleteAll(['penawaran_id' => $pen->id]);
                    $pen->delete();
                }
                QuotationVersion::deleteAll(['minikompetisi_id' => $mkId, 'vendor_id' => $id]);
            }

            $vendor->delete();

            // Recalculate ranking setelah vendor dihapus
            $mk = $this->findModel($mkId);
            if (!empty($mk->minikompetisiPenawarans)) {
                $this->calculateRanking($mk);
            }

            $transaction->commit();
            return ['success' => true, 'message' => 'Vendor beserta penawaran berhasil dihapus.', 'minikompetisi_id' => $mkId];

        } catch (\Exception $e) {
            $transaction->rollBack();
            return ['success' => false, 'message' => 'Gagal: ' . $e->getMessage()];
        }
    }

    /**
     * Halaman form dedicated untuk import item dari Excel.
     */
    public function actionImportItemForm($id)
    {
        $model = $this->findModel($id);
        return $this->render('import-item', ['model' => $model]);
    }

    /**
     * Download template Excel untuk diisi item produk.
     */
    public function actionDownloadTemplateItem()
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Template Item');

        // Header info
        $sheet->setCellValue('A1', 'TEMPLATE IMPORT ITEM MINIKOMPETISI');
        $sheet->setCellValue('A2', 'Isi data item mulai dari baris ke-4. Jangan ubah baris header (baris 3).');
        $sheet->setCellValue('A3', 'Nama Produk');
        $sheet->setCellValue('B3', 'Qty');
        $sheet->setCellValue('C3', 'Satuan');
        $sheet->setCellValue('D3', 'Harga HPS (Satuan)');
        $sheet->setCellValue('E3', 'Harga Beli Existing');
        $sheet->setCellValue('F3', 'Link Katalog');

        // Style header row
        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF1F6FEB']],
        ];
        $sheet->getStyle('A3:F3')->applyFromArray($headerStyle);

        // Column widths
        $sheet->getColumnDimension('A')->setWidth(35);
        $sheet->getColumnDimension('B')->setWidth(12);
        $sheet->getColumnDimension('C')->setWidth(15);
        $sheet->getColumnDimension('D')->setWidth(22);
        $sheet->getColumnDimension('E')->setWidth(22);
        $sheet->getColumnDimension('F')->setWidth(22);

        // Contoh baris
        $sheet->setCellValue('A4', 'Contoh: Pipa PVC 4 inch');
        $sheet->setCellValue('B4', 10);
        $sheet->setCellValue('C4', 'batang');
        $sheet->setCellValue('D4', 150000);
        $sheet->setCellValue('E4', 140000);
        $sheet->setCellValue('F4', 'https://example.com');
        $sheet->getStyle('A4:F4')->getFont()->setItalic(true);
        $sheet->getStyle('A4:F4')->getFont()->getColor()->setARGB('FF888888');

        $writer = new Xlsx($spreadsheet);
        $filename = 'Template_Import_Item_Minikompetisi.xlsx';

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment;filename="' . $filename . '"');
        header('Cache-Control: max-age=0');

        $writer->save('php://output');
        exit;
    }

    /**
     * Import item produk dari file Excel.
     * Mengganti semua item yang ada untuk minikompetisi_id ini.
     */
    public function actionImportItem($id)
    {
        $model = $this->findModel($id);

        if (Yii::$app->request->isPost) {
            $file = UploadedFile::getInstanceByName('file_item_excel');

            if ($file) {
                $spreadsheet = IOFactory::load($file->tempName);
                $sheet = $spreadsheet->getActiveSheet();
                $highestRow = $sheet->getHighestRow();

                // Validate minimal ada satu baris data (mulai row 4)
                if ($highestRow < 4) {
                    Yii::$app->session->setFlash('error', 'File Excel kosong atau format tidak valid.');
                    return $this->redirect(['update', 'id' => $id]);
                }

                // Hapus semua item lama
                MinikompetisiItem::deleteAll(['minikompetisi_id' => $id]);

                $imported = 0;
                $errors = [];

                for ($row = 4; $row <= $highestRow; $row++) {
                    $namaProduk = trim((string) $sheet->getCell('A' . $row)->getValue());
                    if ($namaProduk === '')
                        continue; // skip baris kosong

                    $qty = (float) $sheet->getCell('B' . $row)->getValue();
                    $satuan = trim((string) $sheet->getCell('C' . $row)->getValue());
                    $hargaHps = (float) $sheet->getCell('D' . $row)->getValue();
                    $hargaExisting = (float) $sheet->getCell('E' . $row)->getValue();
                    $linkKatalog = trim((string) $sheet->getCell('F' . $row)->getValue());

                    if ($qty <= 0) {
                        $errors[] = 'Baris ' . $row . ': Qty harus lebih dari 0.';
                        continue;
                    }

                    $item = new MinikompetisiItem();
                    $item->minikompetisi_id = $id;
                    $item->nama_produk = $namaProduk;
                    $item->qty = $qty;
                    $item->satuan = $satuan;
                    $item->harga_hps = $hargaHps;
                    $item->harga_existing = $hargaExisting;
                    $item->link_katalog = $linkKatalog;

                    if ($item->save()) {
                        $imported++;
                    } else {
                        $errors[] = 'Baris ' . $row . ': ' . implode(', ', $item->getFirstErrors());
                    }
                }

                if (!empty($errors)) {
                    Yii::$app->session->setFlash('warning', 'Import selesai dengan peringatan: ' . implode(' | ', $errors));
                } else {
                    Yii::$app->session->setFlash('success', $imported . ' item berhasil diimport dari Excel.');
                }
            } else {
                Yii::$app->session->setFlash('error', 'File Excel belum dipilih.');
            }
        }

        return $this->redirect(['view', 'id' => $id]);
    }

    public function actionTemplate($id)
    {
        $model = $this->findModel($id);
        $items = $model->minikompetisiItems;

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $sheet->setCellValue('A1', 'Format Penawaran Minikompetisi');
        $sheet->setCellValue('A2', 'Paket: ' . $model->judul);
        $sheet->setCellValue('A3', 'ID Paket: ' . $model->id); // For parsing purpose

        $sheet->setCellValue('A5', 'ID Item (JANGAN DIUBAH)');
        $sheet->setCellValue('B5', 'Nama Produk');
        $sheet->setCellValue('C5', 'Kuantitas');
        $sheet->setCellValue('D5', 'Satuan');
        $sheet->setCellValue('E5', 'Harga Penawaran Satuan');

        if ($model->metode == 2) {
            $sheet->setCellValue('F5', 'Skor Kualitas (1-100)');
            $sheet->setCellValue('G5', 'Keterangan Kualitas');
            $sheet->setCellValue('H5', 'Link Katalog');
        } else {
            $sheet->setCellValue('F5', 'Link Katalog');
        }

        $row = 6;
        foreach ($items as $item) {
            $sheet->setCellValue('A' . $row, $item->id);
            $sheet->setCellValue('B' . $row, $item->nama_produk);
            $sheet->setCellValue('C' . $row, $item->qty);
            $sheet->setCellValue('D' . $row, $item->satuan);
            $row++;
        }

        $writer = new Xlsx($spreadsheet);
        $filename = 'Template_Penawaran_' . $model->id . '.xlsx';

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment;filename="' . $filename . '"');
        header('Cache-Control: max-age=0');

        $writer->save('php://output');
        exit;
    }

    /**
     * Import vendor quotation — VERSIONED (no delete, append-only).
     * Each upload creates a new quotation_version and quotation_item rows.
     * Also feeds pricing_dataset for analytics.
     */
    public function actionImport($id)
    {
        $model = $this->findModel($id);

        if (Yii::$app->request->isPost) {
            $file = UploadedFile::getInstanceByName('file_excel');
            $vendor_id = (int) Yii::$app->request->post('vendor_id');
            $revisionNote = trim(Yii::$app->request->post('revision_note', ''));

            if ($file && $vendor_id) {
                $transaction = Yii::$app->db->beginTransaction();
                try {
                    // ── 1. Parse Excel ──
                    $spreadsheet = IOFactory::load($file->tempName);
                    $sheet = $spreadsheet->getActiveSheet();
                    $highestRow = $sheet->getHighestRow();

                    // ── 2. Create new quotation_version (no DELETE!) ──
                    $versionSvc = new QuotationVersionService();
                    $version = $versionSvc->createVersion(
                        $id,
                        $vendor_id,
                        null,         // file_path: optional, can save to uploads if needed
                        $revisionNote,
                        Yii::$app->user->isGuest ? null : Yii::$app->user->id
                    );

                    // ── 3. Parse rows into structured items ──
                    $rows = [];
                    $total_harga = 0;
                    $total_skor_kualitas = 0;
                    $jumlah_item = 0;

                    for ($row = 6; $row <= $highestRow; $row++) {
                        $item_id = $sheet->getCell('A' . $row)->getValue();
                        if (!$item_id)
                            continue;

                        $harga = (float) $sheet->getCell('E' . $row)->getValue();
                        $skor_kualitas = 0;
                        $keterangan = '';
                        $link_katalog = '';
                        
                        if ($model->metode == 2) {
                            $skor_kualitas = (float) $sheet->getCell('F' . $row)->getValue();
                            $keterangan = (string) $sheet->getCell('G' . $row)->getValue();
                            $link_katalog = (string) $sheet->getCell('H' . $row)->getValue();
                        } else {
                            $link_katalog = (string) $sheet->getCell('F' . $row)->getValue();
                        }

                        $mItem = MinikompetisiItem::findOne($item_id);
                        if ($mItem) {
                            $rows[] = [
                                'item_id' => (int) $item_id,
                                'harga_penawaran' => $harga,
                                'skor_kualitas' => $skor_kualitas,
                                'keterangan' => $keterangan,
                                'link_katalog' => $link_katalog,
                            ];
                            $total_harga += $harga * $mItem->qty;
                            $total_skor_kualitas += $skor_kualitas;
                            $jumlah_item++;

                            // Also write to old table for backward compat (view.php still reads from it)
                            // This block will be removed after Phase 5 view migration is complete
                            $pItem = new MinikompetisiPenawaranItem();
                            $pItem->penawaran_id = 0; // placeholder — legacy compat
                            $pItem->item_id = (int) $item_id;
                            $pItem->harga_penawaran = $harga;
                            $pItem->skor_kualitas = $skor_kualitas;
                            $pItem->keterangan = $keterangan;
                            $pItem->link_katalog = $link_katalog;
                            // NOT saved here — handled through legacy penawaran below
                        }
                    }

                    // ── 4. Attach structured items to version ──
                    $versionSvc->attachItems($version, $rows);

                    // ── 5. Update version aggregate scores ──
                    $version->total_harga = $total_harga;
                    if ($jumlah_item > 0 && $model->metode == 2) {
                        $version->total_skor_kualitas = round($total_skor_kualitas / $jumlah_item, 2);
                    }
                    $version->save(false);

                    // ── 6. Legacy: also update old penawaran table for backward compat ──
                    // Delete old and recreate so existing view.php still works
                    MinikompetisiPenawaran::deleteAll([
                        'minikompetisi_id' => $id,
                        'vendor_id' => $vendor_id
                    ]);
                    $penawaran = new MinikompetisiPenawaran();
                    $penawaran->minikompetisi_id = $id;
                    $penawaran->vendor_id = $vendor_id;
                    $penawaran->created_at = date('Y-m-d H:i:s');
                    $penawaran->total_harga = $total_harga;
                    $penawaran->total_skor_kualitas = ($jumlah_item > 0 && $model->metode == 2)
                        ? round($total_skor_kualitas / $jumlah_item, 2)
                        : 0;
                    if ($penawaran->save()) {
                        foreach ($rows as $r) {
                            $pItem = new MinikompetisiPenawaranItem();
                            $pItem->penawaran_id = $penawaran->id;
                            $pItem->item_id = $r['item_id'];
                            $pItem->harga_penawaran = $r['harga_penawaran'];
                            $pItem->skor_kualitas = $r['skor_kualitas'];
                            $pItem->keterangan = $r['keterangan'];
                            $pItem->link_katalog = $r['link_katalog'];
                            $pItem->save(false);
                        }
                    }

                    // ── 7. Recalculate ranking (on latest versions only) ──
                    $this->calculateRanking($model);

                    // Sync winner status to quotation_version
                    $latestVersions = QuotationVersion::find()
                        ->where(['minikompetisi_id' => $id, 'is_latest' => 1])
                        ->all();
                    foreach ($latestVersions as $lv) {
                        $p = MinikompetisiPenawaran::find()
                            ->where(['minikompetisi_id' => $id, 'vendor_id' => $lv->vendor_id])
                            ->one();
                        if ($p) {
                            $lv->total_skor_harga = $p->total_skor_harga;
                            $lv->total_skor_akhir = $p->total_skor_akhir;
                            $lv->ranking = $p->ranking;
                            $lv->is_winner = $p->is_winner;
                            $lv->save(false);
                        }
                    }

                    // ── 8. Ingest into pricing_dataset ──
                    // Refresh version from DB to get updated winner status
                    $version->refresh();
                    $datasetSvc = new PricingDatasetService();
                    $datasetSvc->ingest($version);

                    $transaction->commit();
                    Yii::$app->session->setFlash(
                        'success',
                        "Penawaran versi {$version->version_number} berhasil disimpan dan diranking."
                    );

                } catch (\Exception $e) {
                    $transaction->rollBack();
                    Yii::$app->session->setFlash('error', 'Error: ' . $e->getMessage());
                }

            } else {
                Yii::$app->session->setFlash('error', 'Vendor atau File Excel belum dipilih.');
            }
        }
        return $this->redirect(['view', 'id' => $id]);
    }

    /**
     * Show revision history for a specific vendor in a procurement event.
     * Returns JSON for AJAX or renders partial view.
     */
    public function actionVersionHistory($id, $vendor_id)
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $model = $this->findModel($id);

        $versions = QuotationVersion::find()
            ->where(['minikompetisi_id' => $id, 'vendor_id' => $vendor_id])
            ->orderBy(['version_number' => SORT_ASC])
            ->all();

        $vendor = MinikompetisiVendor::findOne($vendor_id);

        return [
            'vendor' => $vendor ? $vendor->nama_vendor : 'Unknown',
            'versions' => array_map(fn($v) => [
                'id' => $v->id,
                'version_number' => $v->version_number,
                'version_label' => $v->version_label,
                'revision_note' => $v->revision_note,
                'total_harga' => (float) $v->total_harga,
                'skor_akhir' => (float) $v->total_skor_akhir,
                'ranking' => $v->ranking,
                'is_winner' => (int) $v->is_winner,
                'is_latest' => (int) $v->is_latest,
                'uploaded_at' => $v->uploaded_at,
                'status' => $v->getStatusText(),
            ], $versions),
        ];
    }

    /**
     * Price Intelligence Dashboard.
     * Search historical pricing data, vendor competitiveness, price trends.
     */
    public function actionPriceIntelligence()
    {
        $q = Yii::$app->request->get('q', '');
        $companyId = 1; // extend to dynamic if multi-tenant needed
        $results = [];
        $priceRange = null;
        $trend = [];
        $cheapest = [];

        if (!empty($q)) {
            $normQ = ProductNormalizerService::normalize($q);
            $cheapest = PricingDataset::findCheapestVendors($normQ, $companyId);
            $priceRange = PricingDataset::getPriceRange($normQ, $companyId);
            $trend = PricingDataset::getPriceTrend($normQ, $companyId);
        }

        // Recent products from summary (for autocomplete / featured)
        $recentProducts = PriceAnalyticsSummary::find()
            ->where(['company_id' => $companyId])
            ->orderBy(['last_seen_at' => SORT_DESC, 'sample_count' => SORT_DESC])
            ->limit(20)
            ->all();

        return $this->render('price-intelligence/index', [
            'q' => $q,
            'cheapest' => $cheapest,
            'priceRange' => $priceRange,
            'trend' => $trend,
            'recentProducts' => $recentProducts,
        ]);
    }

    /**
     * Vendor Competitiveness Ranking.
     */
    public function actionVendorRanking()
    {
        $companyId = 1;
        $fiscalYear = (int) Yii::$app->request->get('year', date('Y'));

        $leaderboard = VendorPriceIndex::getLeaderboard($companyId, $fiscalYear);

        // Available years
        $years = (new \yii\db\Query())
            ->select('fiscal_year')
            ->distinct()
            ->from('pricing_dataset')
            ->where(['company_id' => $companyId])
            ->andWhere(['IS NOT', 'fiscal_year', null])
            ->orderBy(['fiscal_year' => SORT_DESC])
            ->column();

        return $this->render('price-intelligence/vendor-ranking', [
            'leaderboard' => $leaderboard,
            'fiscalYear' => $fiscalYear,
            'years' => $years,
        ]);
    }

    /**
     * Product Catalog CRUD (for manual normalization).
     * GET: list + search; POST: create new catalog entry.
     */
    public function actionProductCatalog()
    {
        $companyId = 1;
        $q = Yii::$app->request->get('q', '');

        $query = ProductCatalog::find()->where(['company_id' => $companyId, 'is_active' => 1]);
        if (!empty($q)) {
            $query->andWhere(['like', 'canonical_name', $q]);
        }
        $catalog = $query->with('aliases')->orderBy(['canonical_name' => SORT_ASC])->all();

        // Handle AJAX save
        if (Yii::$app->request->isPost) {
            $data = Yii::$app->request->post();
            $pc = new ProductCatalog();
            $pc->company_id = $companyId;
            $pc->canonical_name = trim($data['canonical_name'] ?? '');
            $pc->category = trim($data['category'] ?? '');
            $pc->default_unit = trim($data['default_unit'] ?? '');
            if ($pc->save()) {
                // Save aliases
                $aliases = array_filter(array_map('trim', explode(',', $data['aliases'] ?? '')));
                foreach ($aliases as $alias) {
                    ProductAlias::upsert($pc->id, $alias);
                }
                Yii::$app->session->setFlash('success', 'Katalog produk berhasil ditambahkan.');
            } else {
                Yii::$app->session->setFlash('error', 'Gagal: ' . json_encode($pc->errors));
            }
            return $this->redirect(['product-catalog']);
        }

        return $this->render('price-intelligence/product-catalog', [
            'catalog' => $catalog,
            'q' => $q,
        ]);
    }

    /**
     * Confirm an alias suggestion (after fuzzy match).
     * Called via AJAX POST: {catalog_id, raw_name}
     */
    public function actionConfirmAlias()
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $catalogId = (int) Yii::$app->request->post('catalog_id');
        $rawName = trim(Yii::$app->request->post('raw_name', ''));

        if (!$catalogId || !$rawName) {
            return ['success' => false, 'message' => 'Parameter tidak lengkap.'];
        }

        ProductAlias::upsert($catalogId, $rawName);

        return ['success' => true, 'message' => 'Alias berhasil disimpan.'];
    }

    protected function calculateRanking($model)
    {
        $penawarans = $model->minikompetisiPenawarans;
        if (empty($penawarans))
            return;

        // Method 1 & 3: Harga Terendah (Lowest Price takes 100 skor for price)
        // Method 2: Mix quality and price

        // Batas minimum skor kualitas (hanya berlaku pada metode 2).
        // Vendor dengan total_skor_kualitas <= batas_lolos langsung tidak lolos
        // dan tidak diikutkan dalam perhitungan ranking.
        $batas_lolos = ($model->metode == 2 && $model->batas_lolos !== null)
            ? (float) $model->batas_lolos
            : null;

        // Pisahkan penawaran yang lolos dan yang tidak lolos kualifikasi kualitas
        $lolos    = [];
        $tidakLolos = [];
        foreach ($penawarans as $p) {
            if ($batas_lolos !== null && $p->total_skor_kualitas <= $batas_lolos) {
                $tidakLolos[] = $p;
            } else {
                $lolos[] = $p;
            }
        }

        // Tandai penawaran yang tidak lolos: ranking = 0, is_winner = 0, skor_akhir = 0
        foreach ($tidakLolos as $p) {
            $p->total_skor_harga = 0;
            $p->total_skor_akhir = 0;
            $p->ranking = 0;
            $p->is_winner = 0;
            $p->save(false);
        }

        // Jika tidak ada penawaran yang lolos, selesai
        if (empty($lolos)) {
            return;
        }

        // Cari harga terendah hanya dari penawaran yang lolos
        $lowest_price = null;
        foreach ($lolos as $p) {
            if ($p->total_harga > 0) {
                if ($lowest_price === null || $p->total_harga < $lowest_price) {
                    $lowest_price = $p->total_harga;
                }
            }
        }

        foreach ($lolos as $p) {
            $skor_harga = 0;
            if ($p->total_harga > 0 && $lowest_price > 0) {
                $skor_harga = ($lowest_price / $p->total_harga) * 100; // standard procurement relative formula
            }
            $p->total_skor_harga = $skor_harga;

            if ($model->metode == 1 || $model->metode == 3) {
                // Skoring harga is final
                $p->total_skor_akhir = $skor_harga;
            } elseif ($model->metode == 2) {
                $bobot_h = $model->bobot_harga / 100;
                $bobot_k = $model->bobot_kualitas / 100;
                $p->total_skor_akhir = ($p->total_skor_harga * $bobot_h) + ($p->total_skor_kualitas * $bobot_k);
            }
            $p->save(false);
        }

        // Rank hanya dari penawaran yang lolos (skor_akhir DESC)
        $lolosIds = array_map(fn($p) => $p->id, $lolos);
        $rankedPenawarans = MinikompetisiPenawaran::find()
            ->where(['id' => $lolosIds])
            ->orderBy(['total_skor_akhir' => SORT_DESC])
            ->all();

        $rank = 1;
        foreach ($rankedPenawarans as $p) {
            $p->ranking = $rank++;
            $p->is_winner = ($p->ranking === 1) ? 1 : 0;
            $p->save(false);
        }
    }

    public function actionKonsolidasi($id)
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $model = $this->findModel($id);

        // Items
        $itemRows = [];
        foreach ($model->minikompetisiItems as $item) {
            $itemRows[] = [
                'id' => (int) $item->id,
                'nama_produk' => $item->nama_produk,
                'qty' => (float) $item->qty,
                'satuan' => $item->satuan,
                'harga_hps' => (float) $item->harga_hps,
                'harga_existing' => (float) $item->harga_existing,
                'link_katalog' => $item->link_katalog,
            ];
        }

        // Penawarans with their items
        $penawaranRows = [];
        foreach ($model->minikompetisiPenawarans as $p) {
            $pItems = [];
            foreach ($p->minikompetisiPenawaranItems as $pi) {
                $pItems[] = [
                    'item_id' => (int) $pi->item_id,
                    'harga_penawaran' => (float) $pi->harga_penawaran,
                    'skor_kualitas' => (float) $pi->skor_kualitas,
                    'keterangan' => $pi->keterangan,
                    'link_katalog' => $pi->link_katalog,
                ];
            }
            $penawaranRows[] = [
                'id' => (int) $p->id,
                'vendor_id' => (int) $p->vendor_id,
                'nama_vendor' => $p->vendor ? $p->vendor->nama_vendor : '',
                'total_harga' => (float) $p->total_harga,
                'total_skor_kualitas' => (float) $p->total_skor_kualitas,
                'total_skor_harga' => (float) $p->total_skor_harga,
                'total_skor_akhir' => (float) $p->total_skor_akhir,
                'ranking' => (int) $p->ranking,
                'is_winner' => (int) $p->is_winner,
                'items' => $pItems,
            ];
        }

        return [
            'id' => (int) $model->id,
            'metode' => (int) $model->metode,
            'bobot_kualitas' => (float) $model->bobot_kualitas,
            'bobot_harga' => (float) $model->bobot_harga,
            'items' => $itemRows,
            'penawarans' => $penawaranRows,
        ];
    }

    public function actionPenyediaList($q = null)
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $out = ['results' => []];

        if (!is_null($q)) {
            // Query dari Master Penyedia
            $query1 = (new \yii\db\Query())
                ->select('nama_perusahaan AS id, nama_perusahaan AS text, email_perusahaan AS email')
                ->from('penyedia')
                ->where(['like', 'nama_perusahaan', $q]);

            // Query dari Riwayat Vendor Minikompetisi
            $query2 = (new \yii\db\Query())
                ->select('nama_vendor AS id, nama_vendor AS text, email_vendor AS email')
                ->from('minikompetisi_vendor')
                ->where(['like', 'nama_vendor', $q]);

            // Gabungkan (Union)
            $unionQuery = (new \yii\db\Query())
                ->from(['u' => $query1->union($query2)])
                ->groupBy('id') // Deduplikasi berdasarkan nama (id)
                ->limit(20);

            $data = $unionQuery->all();
            $out['results'] = array_values($data);
        }

        return $out;
    }

    protected function findModel($id)
    {
        if (($model = Minikompetisi::findOne($id)) !== null) {
            return $model;
        }

        throw new NotFoundHttpException('The requested page does not exist.');
    }
    // rangking terpilih
    public function actionRangkingterpilih($id){
        $model=$this->findModel($id);
        $items = $model->minikompetisiItems;
        $vendors = $model->minikompetisiVendors;
        $penawarans = $model->minikompetisiPenawarans;

        $isKualitasHarga = ($model->metode == 2);
        $batas_lolos     = ($isKualitasHarga && $model->batas_lolos !== null)
                            ? (float) $model->batas_lolos
                            : null;
        $bobot_h = $isKualitasHarga ? (float) $model->bobot_harga / 100   : 1.0;
        $bobot_k = $isKualitasHarga ? (float) $model->bobot_kualitas / 100 : 0.0;
        // Prepare ranking data per item
        $itemRankings = [];
        $maxRank = 0;

        foreach ($items as $item) {
            $lolos     = [];
            $tidakLolos = [];

            foreach ($penawarans as $penawaran) {
                foreach ($penawaran->minikompetisiPenawaranItems as $pItem) {
                    if ($pItem->item_id != $item->id || $pItem->harga_penawaran <= 0) {
                        continue;
                    }

                    $entry = [
                        'vendor'        => $penawaran->vendor,
                        'harga'         => (float) $pItem->harga_penawaran,
                        'skor_kualitas' => (float) $pItem->skor_kualitas,
                        'keterangan'    => $pItem->keterangan,
                        'tidak_lolos'   => false,
                    ];

                    // Untuk metode 2: saring berdasarkan batas_lolos
                    if ($isKualitasHarga && $batas_lolos !== null
                        && $entry['skor_kualitas'] <= $batas_lolos
                    ) {
                        $entry['tidak_lolos'] = true;
                        $tidakLolos[] = $entry;
                    } else {
                        $lolos[] = $entry;
                    }
                }
            }

            if ($isKualitasHarga) {
                // Hitung skor_harga relatif dari vendor yang lolos saja
                $hargaMin = null;
                foreach ($lolos as $e) {
                    if ($hargaMin === null || $e['harga'] < $hargaMin) {
                        $hargaMin = $e['harga'];
                    }
                }
                foreach ($lolos as &$e) {
                    $skorHarga = ($hargaMin > 0) ? ($hargaMin / $e['harga']) * 100 : 0;
                    $e['skor_harga'] = round($skorHarga, 2);
                    $e['skor_akhir'] = round(($skorHarga * $bobot_h) + ($e['skor_kualitas'] * $bobot_k), 4);
                }
                unset($e);

                // Sort: skor_akhir DESC (kualitas + harga terbaik)
                usort($lolos, function ($a, $b) {
                    return $b['skor_akhir'] <=> $a['skor_akhir'];
                });

                // Vendor tidak lolos tetap ditampilkan paling bawah (informatif)
                foreach ($tidakLolos as &$e) {
                    $e['skor_harga'] = 0;
                    $e['skor_akhir'] = 0;
                }
                unset($e);

                $itemPenawarans = array_merge($lolos, $tidakLolos);
            } else {
                // Metode 1 / 3: sort harga ascending saja
                $itemPenawarans = $lolos;
                usort($itemPenawarans, function ($a, $b) {
                    return $a['harga'] <=> $b['harga'];
                });
            }

            // Assign rankings
            $ranked = [];
            $rank = 1;
            foreach ($itemPenawarans as $p) {
                $ranked[$rank] = $p;
                if ($rank > $maxRank) {
                    $maxRank = $rank;
                }
                $rank++;
            }

            $itemRankings[$item->id] = [
                'item'     => $item,
                'rankings' => $ranked,
            ];
        }

        return $this->render('viewrangking', [
            'model'        => $model,
            'items'        => $items,
            'vendors'      => $vendors,
            'penawarans'   => $penawarans,
            'itemRankings' => $itemRankings,
            'maxRank'      => $maxRank,
            'batas_lolos'  => $batas_lolos,
        ]);
    }
    public function actionExportExcel($id)
    {
        $model = $this->findModel($id);
        $items = $model->minikompetisiItems;
        $penawarans = $model->minikompetisiPenawarans;

        // Prepare ranking data per item
        $itemRankings = [];
        $maxRank = 0;

        foreach ($items as $item) {
            $itemPenawarans = [];
            foreach ($penawarans as $penawaran) {
                foreach ($penawaran->minikompetisiPenawaranItems as $pItem) {
                    if ($pItem->item_id == $item->id && $pItem->harga_penawaran > 0) {
                        $itemPenawarans[] = [
                            'vendor' => $penawaran->vendor,
                            'harga' => $pItem->harga_penawaran,
                        ];
                    }
                }
            }

            usort($itemPenawarans, function ($a, $b) {
                return $a['harga'] <=> $b['harga'];
            });

            $ranked = [];
            $rank = 1;
            foreach ($itemPenawarans as $p) {
                $ranked[$rank] = $p;
                if ($rank > $maxRank) {
                    $maxRank = $rank;
                }
                $rank++;
            }

            $itemRankings[$item->id] = [
                'item' => $item,
                'rankings' => $ranked,
            ];
        }

        // Create spreadsheet
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        // Set title
        $sheet->setCellValue('A1', 'Ranking Minikompetisi');
        $sheet->setCellValue('A2', 'Judul: ' . $model->judul);
        $sheet->setCellValue('A3', 'Tanggal: ' . Yii::$app->formatter->asDate($model->tanggal));
        $sheet->setCellValue('A4', 'Metode: ' . $model->getMetodeText());
        $sheet->setCellValue('A5', 'Status: ' . $model->getStatusText());

        // Set headers
        $row = 7;
        $col = 1;
        $sheet->setCellValueByColumnAndRow($col++, $row, 'No');
        $sheet->setCellValueByColumnAndRow($col++, $row, 'Nama Produk');
        
        // Store starting column for each rank
        $rankStartCols = [];
        for ($i = 1; $i <= $maxRank; $i++) {
            $rankStartCols[$i] = $col;
            $sheet->setCellValueByColumnAndRow($col++, $row, 'Terpilih ' . $i);
            $col++; // Skip next column for merge
        }

        // Style first row headers
        $headerRange = 'A' . $row . ':' . \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col - 1) . $row;
        $sheet->getStyle($headerRange)->getFont()->setBold(true);
        $sheet->getStyle($headerRange)->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB('FFCCCCCC');
        $sheet->getStyle($headerRange)->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle($headerRange)->getBorders()->getAllBorders()->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);

        // Merge cells for first row (Terpilih columns only, No and Nama Produk remain separate)
        for ($i = 1; $i <= $maxRank; $i++) {
            $startCol = $rankStartCols[$i];
            $endCol = $startCol + 1;
            $sheet->mergeCellsByColumnAndRow($startCol, $row, $endCol, $row);
        }

        // Second row headers
        $row++;
        $col = 1;
        $sheet->setCellValueByColumnAndRow($col++, $row, '');
        $sheet->setCellValueByColumnAndRow($col++, $row, '');
        
        for ($i = 1; $i <= $maxRank; $i++) {
            $sheet->setCellValueByColumnAndRow($col++, $row, 'Perusahaan');
            $sheet->setCellValueByColumnAndRow($col++, $row, 'Harga');
        }

        // Style second row headers
        $headerRange2 = 'A' . $row . ':' . \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col - 1) . $row;
        $sheet->getStyle($headerRange2)->getFont()->setBold(true);
        $sheet->getStyle($headerRange2)->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB('FFDDDDDD');
        $sheet->getStyle($headerRange2)->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle($headerRange2)->getBorders()->getAllBorders()->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);

        // Set data
        $row++;
        $no = 1;
        foreach ($itemRankings as $itemRanking) {
            $item = $itemRanking['item'];
            $rankings = $itemRanking['rankings'];
            
            $col = 1;
            $sheet->setCellValueByColumnAndRow($col, $row, $no++);
            $cell = $sheet->getCellByColumnAndRow($col, $row);
            $sheet->getStyle($cell->getCoordinate())->getBorders()->getAllBorders()->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
            $sheet->getStyle($cell->getCoordinate())->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
            $col++;
            
            $sheet->setCellValueByColumnAndRow($col, $row, $item->nama_produk);
            $cell = $sheet->getCellByColumnAndRow($col, $row);
            $sheet->getStyle($cell->getCoordinate())->getBorders()->getAllBorders()->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
            $col++;
            
            for ($i = 1; $i <= $maxRank; $i++) {
                // Define colors for each rank
                $colors = [
                    1 => 'FFD4EDDA', // Hijau
                    2 => 'FFFFF3CD', // Kuning
                    3 => 'FFF8D7DA', // Merah
                    4 => 'FFE2E3E5', // Abu-abu
                    5 => 'FFD1ECF1', // Biru muda
                    6 => 'FFFCE4EC', // Pink
                    7 => 'FFE0E0E0', // Abu-abu gelap
                    8 => 'FFD1C4E9', // Ungu muda
                    9 => 'FFC8E6C9', // Hijau muda
                    10 => 'FFFFCCBC', // Oranye
                ];
                $color = $colors[$i] ?? 'FFE0E0E0';
                
                if (isset($rankings[$i])) {
                    $rank = $rankings[$i];
                    
                    // Perusahaan cell
                    $sheet->setCellValueByColumnAndRow($col, $row, $rank['vendor']->nama_vendor ?? '-');
                    $cell = $sheet->getCellByColumnAndRow($col, $row);
                    $sheet->getStyle($cell->getCoordinate())->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB($color);
                    $sheet->getStyle($cell->getCoordinate())->getBorders()->getAllBorders()->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
                    $col++;
                    
                    // Harga cell
                    $sheet->setCellValueByColumnAndRow($col, $row, $rank['harga']);
                    $cell = $sheet->getCellByColumnAndRow($col, $row);
                    $sheet->getStyle($cell->getCoordinate())->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB($color);
                    $sheet->getStyle($cell->getCoordinate())->getBorders()->getAllBorders()->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
                    $sheet->getStyle($cell->getCoordinate())->getNumberFormat()->setFormatCode('#,##0');
                    $col++;
                } else {
                    // Empty cells with color
                    $sheet->setCellValueByColumnAndRow($col, $row, '-');
                    $cell = $sheet->getCellByColumnAndRow($col, $row);
                    $sheet->getStyle($cell->getCoordinate())->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB($color);
                    $sheet->getStyle($cell->getCoordinate())->getBorders()->getAllBorders()->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
                    $sheet->getStyle($cell->getCoordinate())->getFont()->getColor()->setARGB('FF999999');
                    $col++;
                    
                    $sheet->setCellValueByColumnAndRow($col, $row, '-');
                    $cell = $sheet->getCellByColumnAndRow($col, $row);
                    $sheet->getStyle($cell->getCoordinate())->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB($color);
                    $sheet->getStyle($cell->getCoordinate())->getBorders()->getAllBorders()->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
                    $sheet->getStyle($cell->getCoordinate())->getFont()->getColor()->setARGB('FF999999');
                    $col++;
                }
            }
            $row++;
        }

        // Auto size columns
        foreach (range(1, $col - 1) as $colIndex) {
            $sheet->getColumnDimensionByColumn($colIndex)->setAutoSize(true);
        }

        // Save file
        $filename = 'Ranking_' . $model->judul . '_' . date('Y-m-d') . '.xlsx';
        $writer = new Xlsx($spreadsheet);
        
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment;filename="' . $filename . '"');
        header('Cache-Control: max-age=0');
        
        $writer->save('php://output');
        exit;
    }

    public function actionExportPdf($id)
    {
        $model = $this->findModel($id);
        $items = $model->minikompetisiItems;
        $vendors = $model->minikompetisiVendors;
        $penawarans = $model->minikompetisiPenawarans;

        // Prepare ranking data per item
        $itemRankings = [];
        $maxRank = 0;

        foreach ($items as $item) {
            $itemPenawarans = [];
            foreach ($penawarans as $penawaran) {
                foreach ($penawaran->minikompetisiPenawaranItems as $pItem) {
                    if ($pItem->item_id == $item->id && $pItem->harga_penawaran > 0) {
                        $itemPenawarans[] = [
                            'vendor' => $penawaran->vendor,
                            'harga' => $pItem->harga_penawaran,
                        ];
                    }
                }
            }

            usort($itemPenawarans, function ($a, $b) {
                return $a['harga'] <=> $b['harga'];
            });

            $ranked = [];
            $rank = 1;
            foreach ($itemPenawarans as $p) {
                $ranked[$rank] = $p;
                if ($rank > $maxRank) {
                    $maxRank = $rank;
                }
                $rank++;
            }

            $itemRankings[$item->id] = [
                'item' => $item,
                'rankings' => $ranked,
            ];
        }

        $content = $this->renderPartial('_pdf', [
            'model' => $model,
            'itemRankings' => $itemRankings,
            'maxRank' => $maxRank,
        ]);

        $pdf = new Pdf([
            'mode' => Pdf::MODE_CORE,
            'format' => Pdf::FORMAT_A4,
            'orientation' => Pdf::ORIENT_LANDSCAPE,
            'destination' => Pdf::DEST_BROWSER,
            'content' => $content,
            'cssFile' => '@vendor/kartik-v/yii2-mpdf/src/assets/kv-mpdf-bootstrap.min.css',
            'cssInline' => '
                .rank-1 { background-color: #d4edda !important; }
                .rank-2 { background-color: #fff3cd !important; }
                .rank-3 { background-color: #f8d7da !important; }
                .rank-4 { background-color: #e2e3e5 !important; }
                .rank-5 { background-color: #d1ecf1 !important; }
                table { border-collapse: collapse; width: 100%; }
                th, td { border: 1px solid #000; padding: 5px; text-align: left; }
                th { background-color: #f2f2f2; font-weight: bold; }
                .text-right { text-align: right; }
                .text-center { text-align: center; }
            ',
            'options' => [
                'title' => 'Ranking Report - ' . $model->judul,
                'subject' => 'Ranking Report',
            ],
            'methods' => [
                'SetHeader' => ['{TITLE}'],
                'SetFooter' => ['{PAGENO}'],
            ]
        ]);

        return $pdf->render();
    }

    /* ─────────────── TRIAL FORM MANAGEMENT (ADMIN) ─────────────── */

    /**
     * Manage trial questions for a minikompetisi
     */
    public function actionTrialQuestions($id)
    {
        $model = $this->findModel($id);
        
        // Only allow for Kualitas & Harga method
        if ($model->metode != 2) {
            Yii::$app->session->setFlash('error', 'Form trial hanya tersedia untuk metode Kualitas & Harga.');
            return $this->redirect(['view', 'id' => $id]);
        }

        $questions = MinikompetisiTrialQuestion::find()
            ->where(['minikompetisi_id' => $id])
            ->orderBy(['urutan' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        $newQuestion = new MinikompetisiTrialQuestion();
        $newQuestion->minikompetisi_id = $id;
        $newQuestion->tipe_jawaban = MinikompetisiTrialQuestion::TIPE_SKALA;

        if ($newQuestion->load(Yii::$app->request->post()) && $newQuestion->save()) {
            Yii::$app->session->setFlash('success', 'Pertanyaan berhasil ditambahkan.');
            return $this->redirect(['trial-questions', 'id' => $id]);
        }

        return $this->render('trial_questions', [
            'model' => $model,
            'questions' => $questions,
            'newQuestion' => $newQuestion,
        ]);
    }

    /**
     * Update trial question
     */
    public function actionUpdateTrialQuestion($id)
    {
        $question = MinikompetisiTrialQuestion::findOne($id);
        if (!$question) {
            throw new NotFoundHttpException('Pertanyaan tidak ditemukan.');
        }

        if ($question->load(Yii::$app->request->post()) && $question->save()) {
            Yii::$app->session->setFlash('success', 'Pertanyaan berhasil diperbarui.');
            return $this->redirect(['trial-questions', 'id' => $question->minikompetisi_id]);
        }

        return $this->render('update_trial_question', [
            'question' => $question,
        ]);
    }

    /**
     * Delete trial question
     */
    public function actionDeleteTrialQuestion($id)
    {
        $question = MinikompetisiTrialQuestion::findOne($id);
        if ($question) {
            $minikompetisiId = $question->minikompetisi_id;
            $question->delete();
            Yii::$app->session->setFlash('success', 'Pertanyaan berhasil dihapus.');
            return $this->redirect(['trial-questions', 'id' => $minikompetisiId]);
        }
        return $this->goBack();
    }

    /* ─────────────── TRIAL ANSWER SUBMISSION (OPERATOR) ─────────────── */

    /**
     * Submit trial answers for a vendor's products
     */
    public function actionTrialAnswer($penawaran_id)
    {
        $penawaran = MinikompetisiPenawaran::findOne($penawaran_id);
        if (!$penawaran) {
            throw new NotFoundHttpException('Penawaran tidak ditemukan.');
        }

        $minikompetisi = $penawaran->minikompetisi;
        
        // Only allow for Kualitas & Harga method
        if ($minikompetisi->metode != 2) {
            Yii::$app->session->setFlash('error', 'Form trial hanya tersedia untuk metode Kualitas & Harga.');
            return $this->redirect(['view', 'id' => $minikompetisi->id]);
        }

        // Get all questions for this minikompetisi
        $questions = MinikompetisiTrialQuestion::find()
            ->where(['minikompetisi_id' => $minikompetisi->id])
            ->orderBy(['urutan' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        if (empty($questions)) {
            Yii::$app->session->setFlash('warning', 'Belum ada pertanyaan trial yang dibuat untuk minikompetisi ini.');
            return $this->redirect(['view', 'id' => $minikompetisi->id]);
        }

        // Load existing answers or create new ones
        $answers = [];
        foreach ($questions as $question) {
            $answer = MinikompetisiTrialAnswer::find()
                ->where(['question_id' => $question->id, 'penawaran_id' => $penawaran_id])
                ->one();
            if (!$answer) {
                $answer = new MinikompetisiTrialAnswer();
                $answer->question_id = $question->id;
                $answer->penawaran_id = $penawaran_id;
                $answer->tanggal_isi = date('Y-m-d');
            }
            $answers[$question->id] = $answer;
        }

        if (Yii::$app->request->isPost) {
            $allSaved = true;
            foreach ($answers as $answer) {
                if ($answer->load(Yii::$app->request->post(), 'MinikompetisiTrialAnswer_' . $answer->question_id)) {
                    if (!$answer->save()) {
                        $allSaved = false;
                    }
                }
            }

            if ($allSaved) {
                Yii::$app->session->setFlash('success', 'Jawaban trial berhasil disimpan.');
                return $this->redirect(['trial-result', 'penawaran_id' => $penawaran_id]);
            }
        }

        return $this->render('trial_answer', [
            'penawaran' => $penawaran,
            'minikompetisi' => $minikompetisi,
            'questions' => $questions,
            'answers' => $answers,
        ]);
    }

    /* ─────────────── TRIAL RESULTS VIEW (VENDOR/PUBLIC) ─────────────── */

    /**
     * View trial results for a vendor
     */
    public function actionTrialResult($penawaran_id)
    {
        $penawaran = MinikompetisiPenawaran::findOne($penawaran_id);
        if (!$penawaran) {
            throw new NotFoundHttpException('Penawaran tidak ditemukan.');
        }

        $minikompetisi = $penawaran->minikompetisi;
        
        // Get all questions with answers
        $questions = MinikompetisiTrialQuestion::find()
            ->where(['minikompetisi_id' => $minikompetisi->id])
            ->orderBy(['urutan' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        $answers = [];
        foreach ($questions as $question) {
            $answer = MinikompetisiTrialAnswer::find()
                ->where(['question_id' => $question->id, 'penawaran_id' => $penawaran_id])
                ->one();
            $answers[$question->id] = $answer;
        }

        return $this->render('trial_result', [
            'penawaran' => $penawaran,
            'minikompetisi' => $minikompetisi,
            'questions' => $questions,
            'answers' => $answers,
        ]);
    }

    /**
     * Public view for trial results (accessible by vendors)
     */
    public function actionPublicTrialResult($token)
    {
        // Find penawaran by token (you may need to add a token field to penawaran table)
        // For now, use penawaran_id directly
        return $this->redirect(['trial-result', 'penawaran_id' => $token]);
    }
}

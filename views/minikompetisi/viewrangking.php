<?php

use yii\helpers\Html;
use yii\helpers\Url;

$this->title = 'Ranking - ' . $model->judul;
$this->params['breadcrumbs'][] = ['label' => 'Ranking Minikompetisi', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;

$isMetode2 = ($model->metode == 2);
// $batas_lolos dikirim dari controller (null jika tidak diset / bukan metode 2)
$batas_lolos = $batas_lolos ?? null;
?>

<div class="minikompetisi-ranking-view">
    <style>
        .rank-1  { background-color: #d4edda !important; }
        .rank-2  { background-color: #fff3cd !important; }
        .rank-3  { background-color: #f8d7da !important; }
        .rank-4  { background-color: #e2e3e5 !important; }
        .rank-5  { background-color: #d1ecf1 !important; }
        .rank-6  { background-color: #fce4ec !important; }
        .rank-7  { background-color: #e0e0e0 !important; }
        .rank-8  { background-color: #d1c4e9 !important; }
        .rank-9  { background-color: #c8e6c9 !important; }
        .rank-10 { background-color: #ffccbc !important; }

        /* Baris / sel vendor yang tidak lolos kualifikasi kualitas */
        .tidak-lolos-cell {
            background-color: #f5c6cb !important;
            color: #721c24 !important;
            opacity: 0.75;
        }
        .tidak-lolos-label {
            display: inline-block;
            font-size: 10px;
            background: #dc3545;
            color: #fff;
            border-radius: 3px;
            padding: 1px 4px;
            margin-top: 2px;
            white-space: nowrap;
        }
        /* Badge skor kualitas */
        .skor-kualitas-pill {
            display: inline-block;
            font-size: 11px;
            font-weight: 600;
            padding: 2px 7px;
            border-radius: 10px;
            background: rgba(0,0,0,.08);
        }
        /* Badge skor akhir */
        .skor-akhir-pill {
            display: inline-block;
            font-size: 10px;
            padding: 1px 5px;
            border-radius: 8px;
            background: rgba(0,100,200,.12);
            color: #004085;
        }
    </style>

    <div class="card card-outline card-success">
        <div class="card-header">
            <h3 class="card-title">
                <i class="fas fa-trophy"></i> <?= Html::encode($this->title) ?>
            </h3>
            <div class="card-tools">
                <?= Html::a('<i class="fas fa-arrow-left"></i> Kembali', ['view','id'=>$model->id], ['class' => 'btn btn-secondary btn-sm']) ?>
                <?= Html::a('<i class="fas fa-file-excel"></i> Export Excel', ['export-excel', 'id' => $model->id], ['class' => 'btn btn-success btn-sm', 'target' => '_blank']) ?>
                <?= Html::a('<i class="fas fa-file-pdf"></i> Export PDF', ['export-pdf', 'id' => $model->id], ['class' => 'btn btn-danger btn-sm', 'target' => '_blank']) ?>
            </div>
        </div>
        <div class="card-body">

            <!-- Info header -->
            <div class="row mb-4">
                <div class="col-md-6">
                    <table class="table table-sm table-bordered">
                        <tr><th width="30%">Judul</th><td><?= Html::encode($model->judul) ?></td></tr>
                        <tr><th>Tanggal</th><td><?= Yii::$app->formatter->asDate($model->tanggal) ?></td></tr>
                        <tr><th>Metode</th><td><?= Html::encode($model->getMetodeText()) ?></td></tr>
                    </table>
                </div>
                <div class="col-md-6">
                    <?php if ($isMetode2): ?>
                        <table class="table table-sm table-bordered">
                            <tr>
                                <th width="40%">Bobot Harga</th>
                                <td><?= $model->bobot_harga ?>%</td>
                            </tr>
                            <tr>
                                <th>Bobot Kualitas</th>
                                <td><?= $model->bobot_kualitas ?>%</td>
                            </tr>
                            <tr>
                                <th>Batas Lolos Kualitas</th>
                                <td>
                                    <?php if ($batas_lolos !== null): ?>
                                        <span class="badge badge-danger">
                                            <i class="fas fa-filter"></i>
                                            Skor &le; <?= $batas_lolos ?> &rarr; Tidak Lolos
                                        </span>
                                    <?php else: ?>
                                        <span class="text-muted">Tidak diset</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        </table>
                        <?php if ($batas_lolos !== null): ?>
                            <div class="alert alert-warning p-2 mb-0" style="font-size:12px;">
                                <i class="fas fa-exclamation-triangle"></i>
                                Vendor dengan <strong>skor kualitas &le; <?= $batas_lolos ?></strong> pada suatu item
                                dinyatakan <strong>tidak lolos kualifikasi</strong> untuk item tersebut dan
                                diletakkan di bawah (ditandai merah). Ranking dihitung dari vendor yang lolos saja.
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>

            <hr>

            <h4 class="mb-3"><i class="fas fa-list-ol"></i> Ranking Per Item</h4>

            <div class="table-responsive">
                <table class="table table-bordered table-sm" style="font-size:13px;">
                    <thead class="thead-white">
                        <tr>
                            <th rowspan="2" width="3%">No</th>
                            <th rowspan="2" width="18%">Nama Produk</th>
                            <?php for ($i = 1; $i <= $maxRank; $i++): ?>
                                <?php $colorClass = 'rank-' . ($i > 10 ? 10 : $i); ?>
                                <?php $colspan = $isMetode2 ? 4 : 2; ?>
                                <th colspan="<?= $colspan ?>" class="text-center <?= $colorClass ?>">
                                    Harga Terbaik <?= $i ?>
                                </th>
                            <?php endfor; ?>
                        </tr>
                        <tr>
                            <?php for ($i = 1; $i <= $maxRank; $i++): ?>
                                <?php $colorClass = 'rank-' . ($i > 10 ? 10 : $i); ?>
                                <th class="<?= $colorClass ?>">Perusahaan</th>
                                <?php if ($isMetode2): ?>
                                    <th class="<?= $colorClass ?> text-center">Skor<br>Kualitas</th>
                                    <th class="<?= $colorClass ?> text-center">Skor<br>Akhir</th>
                                <?php endif; ?>
                                <th class="<?= $colorClass ?> text-right">Harga</th>
                            <?php endfor; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php $no = 1; ?>
                        <?php foreach ($itemRankings as $itemRanking): ?>
                            <?php $item = $itemRanking['item']; ?>
                            <?php $rankings = $itemRanking['rankings']; ?>
                            <tr>
                                <td><?= $no++ ?></td>
                                <td>
                                    <?= Html::encode($item->nama_produk) ?>
                                    <br><small class="text-muted"><?= $item->qty ?> <?= Html::encode($item->satuan) ?> | HPS: <?= number_format($item->harga_hps, 0, ',', '.') ?></small>
                                </td>

                                <?php for ($i = 1; $i <= $maxRank; $i++): ?>
                                    <?php $colorClass = 'rank-' . ($i > 10 ? 10 : $i); ?>
                                    <?php if (isset($rankings[$i])): ?>
                                        <?php $rank = $rankings[$i]; ?>
                                        <?php $tidakLolos = !empty($rank['tidak_lolos']); ?>
                                        <?php $cellClass = $tidakLolos ? 'tidak-lolos-cell' : $colorClass; ?>

                                        <td class="<?= $cellClass ?>">
                                            <?= Html::encode($rank['vendor']->nama_vendor ?? '-') ?>
                                            <?php if ($tidakLolos): ?>
                                                <br><span class="tidak-lolos-label">✗ Tidak Lolos</span>
                                            <?php endif; ?>
                                        </td>

                                        <?php if ($isMetode2): ?>
                                            <td class="<?= $cellClass ?> text-center">
                                                <span class="skor-kualitas-pill <?= $tidakLolos ? 'bg-danger text-white' : '' ?>">
                                                    <?= number_format((float)($rank['skor_kualitas'] ?? 0), 1) ?>
                                                </span>
                                                <?php if ($batas_lolos !== null && !$tidakLolos): ?>
                                                    <br><small class="text-success" style="font-size:10px;">&#10003; lolos</small>
                                                <?php endif; ?>
                                            </td>
                                            <td class="<?= $cellClass ?> text-center">
                                                <?php if (!$tidakLolos && isset($rank['skor_akhir'])): ?>
                                                    <span class="skor-akhir-pill">
                                                        <?= number_format((float)$rank['skor_akhir'], 2) ?>
                                                    </span>
                                                <?php else: ?>
                                                    <span class="text-muted">-</span>
                                                <?php endif; ?>
                                            </td>
                                        <?php endif; ?>

                                        <td class="<?= $cellClass ?> text-right">
                                            <?= number_format($rank['harga'], 0, ',', '.') ?>
                                        </td>

                                    <?php else: ?>
                                        <td class="text-muted">-</td>
                                        <?php if ($isMetode2): ?>
                                            <td class="text-muted text-center">-</td>
                                            <td class="text-muted text-center">-</td>
                                        <?php endif; ?>
                                        <td class="text-muted text-right">-</td>
                                    <?php endif; ?>
                                <?php endfor; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($isMetode2): ?>
                <div class="mt-3 p-2 border rounded" style="font-size:12px; background:#f8f9fa;">
                    <strong><i class="fas fa-info-circle"></i> Keterangan Metode Kualitas &amp; Harga:</strong><br>
                    Urutan per item dihitung dengan rumus:
                    <code>Skor Akhir = (Skor Harga × <?= $model->bobot_harga ?>%) + (Skor Kualitas × <?= $model->bobot_kualitas ?>%)</code><br>
                    Skor Harga = (Harga Terendah &divide; Harga Vendor) × 100.
                    <?php if ($batas_lolos !== null): ?>
                        Vendor dengan <strong>Skor Kualitas &le; <?= $batas_lolos ?></strong> dikecualikan dari ranking dan ditampilkan dengan latar merah.
                    <?php endif; ?>
                </div>
            <?php endif; ?>

        </div>
    </div>
</div>

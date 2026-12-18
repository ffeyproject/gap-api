<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use App\Sc;
use App\Mo;
use App\Wo;
use App\User;
use Illuminate\Support\Facades\DB;

class MarketingController extends Controller
{


    private const A           = 1;
    private const B           = 2;
    private const C           = 3;
    private const PK          = 4;
    private const Sample      = 5;
    private const A_PLUS  = 7;
    private const A_ASTERISK  = 8;

        public function getMarketing()
    {
        $marketings = \DB::table('trn_sc as sc')
            ->join('user as u', 'u.id', '=', 'sc.marketing_id')
            ->where('u.status', 10)
            ->select('u.id', 'u.full_name', 'u.username')
            ->distinct()
            ->get()
            ->map(function ($u) {
                return [
                    'id'   => $u->id,
                    'name' => !empty(trim($u->full_name)) ? $u->full_name : $u->username,
                ];
            })
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return response()->json($marketings);
    }



    public function outstanding(Request $request)
    {
        // Validasi input
        $query = $request->query();

        $validator = Validator::make($query, [
            'customer_id'  => 'nullable|numeric',
            'marketing_id' => 'nullable|numeric',
            'start_date'  => 'required|date',
            'end_date'    => 'required|date',
            'po_no'       => 'nullable|string',
            'no_wo'       => 'nullable|string',
            'wo_greige'   => 'nullable|string',
            'is_sisaan'   => 'nullable',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Validation failed',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $validated  = $validator->validated();
        $customerId  = $validated['customer_id'] ?? null;
        $marketingId = $validated['marketing_id'] ?? null;
        $startDate   = $validated['start_date'];
        $endDate    = $validated['end_date'];
        $poNo       = $validated['po_no'] ?? null;
        $noWo       = $validated['no_wo'] ?? null;
        $woGreige   = $validated['wo_greige'] ?? null;
        $isSisaan   = filter_var($request->query('is_sisaan', false), FILTER_VALIDATE_BOOLEAN) || $request->query('is_sisaan') === '1';

        if (!$customerId && !$marketingId) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Validation failed',
                'errors'  => ['customer_id' => ['Pilih Customer atau Marketing terlebih dahulu']],
            ], 422);
        }

        // Ambil qty per grade dari Inspecting (punya kartu proses)
        $qtySumByKartu = \DB::table('trn_inspecting as i')
            ->join('inspecting_item as ii', 'ii.inspecting_id', '=', 'i.id')
            ->select(
                'i.kartu_process_dyeing_id',
                'ii.grade',
                \DB::raw('SUM(ii.qty) as qty_sum'),
                \DB::raw('MIN(i.unit) as unit')
            )
            ->whereIn('i.status', [1, 2, 3, 4, 5])
            ->groupBy('i.kartu_process_dyeing_id', 'ii.grade')
            ->get()
            ->groupBy('kartu_process_dyeing_id')
            ->map(function ($rows) {
                $data = [
                    'unit'   => $rows->first()->unit,
                    'grades' => [],
                ];
                foreach ($rows as $row) {
                    $data['grades'][$row->grade] = $row->qty_sum;
                }
                return $data;
            });

        // Ambil qty per grade dari Inspecting MKLBJ (by wo_color_id)
        $qtyMklbj = \DB::table('inspecting_mkl_bj as im')
            ->join('inspecting_mkl_bj_items as imi', 'imi.inspecting_id', '=', 'im.id')
            ->select(
                'im.wo_color_id',
                'imi.grade',
                \DB::raw('SUM(imi.qty) as qty_sum')
            )
            ->whereIn('im.status', [1, 2, 3, 4])
            ->groupBy('im.wo_color_id', 'imi.grade')
            ->get()
            ->groupBy('wo_color_id')
            ->map(function ($rows) {
                $gradeLabels = [
                    1 => 'A',
                    2 => 'B',
                    3 => 'C',
                    4 => 'PK',
                    5 => 'Sample',
                    6 => 'A+',
                    7 => 'A*',
                    'A' => 'A',
                    'B' => 'B',
                    'C' => 'C',
                    'PK' => 'PK',
                    'Sample' => 'Sample',
                    'A_PLUS' => 'A+',
                    'A_ASTERISK' => 'A*',
                ];

                $data = ['grades' => []];
                foreach ($rows as $row) {
                    $label = $gradeLabels[$row->grade] ?? $row->grade;
                    $data['grades'][$label] = ($data['grades'][$label] ?? 0) + $row->qty_sum;
                }
                return $data;
            });

        $moStatuses = $isSisaan ? [2, 3] : [2, 3, 5];
        if (!empty($noWo) || !empty($poNo)) {
            $moStatuses = [2, 3, 5];
        }

        // Ambil data SC dengan relasi MO, WO, proses
        $scs = Sc::whereHas('mo', function ($query) use ($poNo, $noWo, $woGreige, $moStatuses) {
                $query->whereIn('status', $moStatuses)
                    ->where('process', 1)
                    ->when($poNo, function ($q) use ($poNo) {
                        $q->whereNotNull('no_po')
                        ->where('no_po', 'like', "%{$poNo}%");
                    })
                    ->when($noWo || $woGreige, function ($mq) use ($noWo, $woGreige) {
                        $mq->whereHas('wo', function ($woQuery) use ($noWo, $woGreige) {
                            $woQuery->when($noWo, function ($wq) use ($noWo) {
                                    $wq->whereNotNull('no')
                                    ->where('no', 'like', "%{$noWo}%");
                                })
                                ->when($woGreige, function ($wq) use ($woGreige) {
                                    $wq->whereHas('greige', function ($gq) use ($woGreige) {
                                        $gq->whereRaw('LOWER(nama_kain) LIKE ?', ['%' . strtolower($woGreige) . '%']);
                                    });
                                });
                        });
                    });
            })
            ->with([
                'customer',
                'marketing',
                'mo' => function ($query) use ($poNo, $noWo, $woGreige, $moStatuses) {
                    $query->whereIn('status', $moStatuses)
                        ->where('process', 1)
                        ->when($poNo, function ($q) use ($poNo) {
                            $q->whereNotNull('no_po')
                            ->where('no_po', 'like', "%{$poNo}%");
                        })
                        ->with([
                            'scGreige.greigeGroup',
                            'moColors:id,mo_id,color,qty',
                            'wo' => function ($woQuery) use ($noWo, $woGreige) {
                                $woQuery->when($noWo, function ($wq) use ($noWo) {
                                        $wq->whereNotNull('no')
                                        ->where('no', 'like', "%{$noWo}%");
                                    })
                                    ->when($woGreige, function ($wq) use ($woGreige) {
                                        $wq->whereHas('greige', function ($gq) use ($woGreige) {
                                            $gq->whereRaw('LOWER(nama_kain) LIKE ?', ['%' . strtolower($woGreige) . '%']);
                                        });
                                    })
                                    ->with([
                                        'greige',
                                        'woColor.kartuProsesDyeings.kartuProsesDyeingItem',
                                        'woColor.kartuProsesDyeings.kartuProsesDyeingProcesses.processDyeing',
                                        'woColor.moColor',
                                    ]);
                            }
                        ]);
                }
            ])
            ->when($customerId, function ($q) use ($customerId) {
                $q->where('cust_id', $customerId);
            })
            ->when($marketingId, function ($q) use ($marketingId) {
                $q->where('marketing_id', $marketingId);
            })
            ->when(empty($noWo) && empty($poNo), function ($q) use ($startDate, $endDate) {
                $q->whereBetween('date', [$startDate, $endDate]);
            })
            ->get();

        $moIds = $scs->pluck('mo')->flatten()->pluck('id')->filter()->unique()->values()->all();
        $woIds = $scs->pluck('mo')->flatten()->pluck('wo')->flatten()->pluck('id')->filter()->unique()->values()->all();
        $gudangJadiByWoColor = $this->getGudangJadiByWoColor($woIds);

        // Ambil data pengiriman buyer per MO
        $kirimByMo = empty($moIds) ? collect([]) : \DB::table('trn_kirim_buyer as k')
            ->join('trn_kirim_buyer_item as i', 'i.kirim_buyer_id', '=', 'k.id')
            ->whereIn('k.mo_id', $moIds)
            ->groupBy('k.mo_id')
            ->select('k.mo_id', \DB::raw('SUM(i.qty) as total_kirim'))
            ->pluck('total_kirim', 'k.mo_id');

        // Ambil data retur dari pengiriman buyer (gudang jadi) per MO, menambah sisa qty
        $returByMo = empty($moIds) ? collect([]) : \DB::table('trn_retur_buyer as r')
            ->join('trn_retur_buyer_item as ri', 'ri.retur_buyer_id', '=', 'r.id')
            ->whereIn('r.mo_id', $moIds)
            ->where('r.jenis_gudang', 1)
            ->groupBy('r.mo_id')
            ->select('r.mo_id', \DB::raw('SUM(ri.qty) as total_retur'))
            ->pluck('total_retur', 'r.mo_id');

        // Ambil data mutasi ex finish (status = 5) per MO
        $mutasiEfByMo = empty($moIds) ? collect([]) : \DB::table('trn_gudang_jadi as gj')
            ->join('trn_wo as wo', 'wo.id', '=', 'gj.wo_id')
            ->where('gj.status', 5)
            ->whereIn('wo.mo_id', $moIds)
            ->groupBy('wo.mo_id')
            ->select('wo.mo_id', \DB::raw('SUM(gj.qty) as total_mutasi_ef'))
            ->pluck('total_mutasi_ef', 'wo.mo_id');

        // canonical grade keys
        $gradeKeys = ['A','A+','A*','B','C','PK','Sample'];

        // Format hasil group per SC
        $formatted = $scs->map(function ($sc) use ($qtySumByKartu, $qtyMklbj, $gradeKeys, $kirimByMo, $returByMo, $mutasiEfByMo, $gudangJadiByWoColor, $isSisaan, $noWo, $woGreige) {
            $moList = $sc->mo ? $sc->mo->map(function ($mo) use ($qtySumByKartu, $qtyMklbj, $gradeKeys, $kirimByMo, $returByMo, $mutasiEfByMo, $gudangJadiByWoColor, $isSisaan, $noWo, $woGreige) {
                // Perhitungan Qty MO target (Yard / Meter)
                $moColorBatch = (float) collect($mo->moColors)->sum('qty');
                $woColorBatch = (float) collect($mo->wo)->flatMap(function ($w) {
                    return $w->woColor ?? [];
                })->sum('qty');
                $totalBatchMo = $moColorBatch > 0 ? $moColorBatch : $woColorBatch;
                $gg = $mo->scGreige ? $mo->scGreige->greigeGroup : null;
                $perBatch = (float) ($gg->qty_per_batch ?? 1);
                $susut = (float) ($gg->nilai_penyusutan ?? 0);
                $priceParam = (int) ($mo->scGreige->price_param ?? 1);
                $targetQtyMo = $totalBatchMo * $perBatch * (1 - ($susut / 100));
                if ($priceParam === 2) {
                    $targetQtyMo *= 1.093613298;
                }
                $kirimBuyer = (float) ($kirimByMo->get($mo->id, 0));
                $mutasiEf   = (float) ($mutasiEfByMo->get($mo->id, 0));
                $totalKirim = $kirimBuyer + $mutasiEf;
                $totalRetur = (float) ($returByMo->get($mo->id, 0));
                $sisaQty = $targetQtyMo - $totalKirim + $totalRetur;

                // Jika menu sisaan: jangan muncul sisaan jika toleransi sisa <= 5% dari target Qty MO (-5% toleransi kirim)
                if ($isSisaan && $targetQtyMo > 0 && ($sisaQty <= ($targetQtyMo * 0.05))) {
                    return null;
                }

                $woList = $mo->wo ? $mo->wo->map(function ($wo) use ($qtySumByKartu, $qtyMklbj, $gradeKeys, $gudangJadiByWoColor) {
                    return [
                        'wo_no'     => $wo->no,
                        'wo_date'   => $wo->date,
                        'wo_greige' => optional($wo->greige)->nama_kain,
                        'wo_colors' => $wo->woColor->map(function ($woColor) use ($qtySumByKartu, $qtyMklbj, $gradeKeys, $wo, $gudangJadiByWoColor) {
                            // MKLBJ grades for this wo_color
                            $mklbjGrades = $qtyMklbj->get($woColor->id)['grades'] ?? [];

                            // aggregate KP all grades (numeric keys possible)
                            $kpAllGrades = $woColor->kartuProsesDyeings->flatMap(function ($kp) use ($qtySumByKartu) {
                                $qtyData = $qtySumByKartu->get($kp->id, ['grades' => []]);
                                return $qtyData['grades'];
                            })->toArray();

                            // map numeric grade keys to labels and sum KP totals
                            $mapNumToLabel = [
                                1 => 'A',
                                2 => 'B',
                                3 => 'C',
                                4 => 'PK',
                                5 => 'Sample',
                                6 => 'A+',
                                7 => 'A*',
                            ];
                            $combined = [];
                            foreach ($kpAllGrades as $k => $v) {
                                if (is_numeric($k)) {
                                    $label = $mapNumToLabel[(int)$k] ?? (string)$k;
                                } else {
                                    $label = (string)$k;
                                }
                                $combined[$label] = ($combined[$label] ?? 0) + $v;
                            }
                            // tambah MKLBJ (sekali)
                            foreach ($mklbjGrades as $label => $v) {
                                $combined[$label] = ($combined[$label] ?? 0) + $v;
                            }

                            // normalisasi total_grades agar semua key ada
                            $combinedNormalized = array_fill_keys($gradeKeys, 0);
                            foreach ($gradeKeys as $gk) {
                                if (isset($combined[$gk])) {
                                    $combinedNormalized[$gk] = 0 + $combined[$gk];
                                }
                            }

                            // build kartu_proses array: KPI values ONLY
                            $kartuProsesArr = $woColor->kartuProsesDyeings->map(function ($kp) use ($qtySumByKartu, $gradeKeys) {
                                $qtyData = $qtySumByKartu->get($kp->id, ['grades' => [], 'unit' => null]);
                                $unitName = $qtyData['unit'] == 1 ? 'Yard' : ($qtyData['unit'] == 2 ? 'Meter' : null);

                                $qtyGradesPerKP = [
                                    'A'   => ($qtyData['grades'][1] ?? 0),
                                    'B'   => ($qtyData['grades'][2] ?? 0),
                                    'C'   => ($qtyData['grades'][3] ?? 0),
                                    'PK'  => ($qtyData['grades'][4] ?? 0),
                                    'Sample' => ($qtyData['grades'][5] ?? 0),
                                    'A+'  => ($qtyData['grades'][6] ?? 0),
                                    'A*'  => ($qtyData['grades'][7] ?? 0),
                                ];

                                return [
                                    'no'   => $kp->nomor_kartu,
                                    'date' => $kp->date,
                                    'berat' => $kp->berat,
                                    'lebar' => $kp->lebar,
                                    'approved' => $kp->approved_at,
                                    'qty_sum_terima' => $qtyGradesPerKP,
                                    'unit' => $unitName,
                                    'items' => $kp->kartuProsesDyeingItem->map(function ($item) {
                                        return [
                                            'roll_no' => $item->roll_no,
                                            'meter'   => $item->meter,
                                        ];
                                    }),
                                    'panjang_greige' => $kp->kartuProsesDyeingItem->sum('panjang_m'),
                                    'processes' => $kp->kartuProsesDyeingProcesses
                                        ? $kp->kartuProsesDyeingProcesses
                                            ->whereIn('process_id', [1, 3, 8, 15, 18, 19, 21, 23, 24])
                                            ->map(function ($process) {
                                                $decoded = json_decode($process->value, true);
                                                $tanggal = $decoded['tanggal'] ?? null;
                                                return [
                                                    'process_id'   => $process->process_id,
                                                    'process_name' => optional($process->processDyeing)->nama_proses,
                                                    'value'        => $tanggal,
                                                    'note'         => $process->note,
                                                ];
                                            })
                                            ->values()
                                        : [],
                                ];
                            })->values();

                            // Jika ada MKLBJ (nilai > 0), append 1 MKLBJ row
                            $hasMklbj = false;
                            foreach ($mklbjGrades as $v) {
                                if ((float)$v > 0) { $hasMklbj = true; break; }
                            }

                            if ($hasMklbj) {
                                $mklbjNormalized = array_fill_keys($gradeKeys, 0);
                                foreach ($gradeKeys as $gk) {
                                    if (isset($mklbjGrades[$gk])) {
                                        $mklbjNormalized[$gk] = 0 + $mklbjGrades[$gk];
                                    }
                                }
                                $kartuProsesArr->push((object)[
                                    'no' => 'INS',
                                    'date' => null,
                                    'berat' => null,
                                    'lebar' => null,
                                    'approved' => null,
                                    'qty_sum_terima' => $mklbjNormalized,
                                    'unit' => null,
                                    'items' => collect([]),
                                    'panjang_greige' => 0,
                                    'processes' => [],
                                    'is_mklbj' => true,
                                ]);
                            }

                            if ($kartuProsesArr->isEmpty()) {
                                $kartuProsesArr = collect([ (object)[
                                    'no' => null,
                                    'date' => null,
                                    'berat' => null,
                                    'lebar' => null,
                                    'approved' => null,
                                    'qty_sum_terima' => array_fill_keys($gradeKeys, 0),
                                    'unit' => null,
                                    'items' => collect([]),
                                    'panjang_greige' => 0,
                                    'processes' => [],
                                ] ]);
                            }

                            $colorName = optional($woColor->moColor)->color;
                            $gjInfo = $this->formatGudangJadiInfo($gudangJadiByWoColor, $wo->id, $colorName);

                            return [
                                'qty'   => $woColor->qty,
                                'color' => $colorName,
                                'kartu_proses' => $kartuProsesArr->values(),
                                'mklbj'        => $mklbjGrades,
                                'total_grades' => $combinedNormalized,
                                'gudang_jadi_qty'   => $gjInfo['qty'],
                                'gudang_jadi_dates' => $gjInfo['dates'],
                            ];
                        })->values(),
                    ];
                }) : [];

                if (($noWo || $woGreige) && count($woList) === 0) {
                    return null;
                }

                // Jika MO belum punya WO (dan tidak sedang filter WO/Greige), tampilkan baris placeholder dari moColors
                if (count($woList) === 0 && empty($noWo) && empty($woGreige)) {
                    $emptyKp = (object)[
                        'no' => null,
                        'date' => null,
                        'berat' => null,
                        'lebar' => null,
                        'approved' => null,
                        'qty_sum_terima' => array_fill_keys($gradeKeys, 0),
                        'unit' => null,
                        'items' => collect([]),
                        'panjang_greige' => 0,
                        'processes' => [],
                    ];

                    $moColorsFallback = collect($mo->moColors)->map(function ($mc) use ($emptyKp, $gradeKeys) {
                        return [
                            'qty'          => $mc->qty,
                            'color'        => $mc->color ?: '-',
                            'kartu_proses' => [clone $emptyKp],
                            'mklbj'        => [],
                            'total_grades' => array_fill_keys($gradeKeys, 0),
                            'gudang_jadi_qty'   => 0,
                            'gudang_jadi_dates' => [],
                        ];
                    })->values();

                    if ($moColorsFallback->isEmpty()) {
                        $moColorsFallback = collect([[
                            'qty'          => 0,
                            'color'        => '-',
                            'kartu_proses' => [clone $emptyKp],
                            'mklbj'        => [],
                            'total_grades' => array_fill_keys($gradeKeys, 0),
                            'gudang_jadi_qty'   => 0,
                            'gudang_jadi_dates' => [],
                        ]]);
                    }

                    $woList = [[
                        'wo_no'     => '-',
                        'wo_date'   => null,
                        'wo_greige' => optional(optional($mo->scGreige)->greigeGroup)->nama_kain ?? '-',
                        'wo_colors' => $moColorsFallback,
                    ]];
                }

                return [
                    'mo_id'             => $mo->id,
                    'mo_no'             => $mo->no ?: '-',
                    'mo_date'           => $mo->date,
                    'mo_po'             => $mo->no_po,
                    'target_qty_mo'     => round($targetQtyMo, 2),
                    'total_kirim_buyer' => round($totalKirim, 2),
                    'total_kirim_murni' => round($kirimBuyer, 2),
                    'total_mutasi_ef'   => round($mutasiEf, 2),
                    'total_retur_buyer' => round($totalRetur, 2),
                    'sisa_qty'          => round(max(0, $targetQtyMo - $totalKirim + $totalRetur), 2),
                    'wo_list'           => $woList,
                ];
            })->filter()->values() : collect([]);

            if ($moList->isEmpty()) {
                return null;
            }

            return [
                'sc_no'          => $sc->no,
                'sc_date'        => $sc->date,
                'customer_id'    => $sc->cust_id,
                'customer_name'  => optional($sc->customer)->name ?? '-',
                'marketing_id'   => $sc->marketing_id,
                'marketing_name' => optional($sc->marketing)->full_name ?? (optional($sc->marketing)->username ?? '-'),
                'mo_list'        => $moList,
            ];
        })->filter()->values();

        return response()->json([
            'status' => 'success',
            'data'   => [
                'grouped_outstanding_items' => $formatted,
            ],
        ]);
    }

    public function outstandingPrinting(Request $request)
    {
        // Validasi input
        $query = $request->query();

        $validator = Validator::make($query, [
            'customer_id'  => 'nullable|numeric',
            'marketing_id' => 'nullable|numeric',
            'start_date'  => 'required|date',
            'end_date'    => 'required|date',
            'po_no'       => 'nullable|string',
            'no_wo'       => 'nullable|string',
            'wo_greige'   => 'nullable|string',
            'is_sisaan'   => 'nullable',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Validation failed',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $validated  = $validator->validated();
        $customerId  = $validated['customer_id'] ?? null;
        $marketingId = $validated['marketing_id'] ?? null;
        $startDate   = $validated['start_date'];
        $endDate    = $validated['end_date'];
        $poNo       = $validated['po_no'] ?? null;
        $noWo       = $validated['no_wo'] ?? null;
        $woGreige   = $validated['wo_greige'] ?? null;
        $isSisaan   = filter_var($request->query('is_sisaan', false), FILTER_VALIDATE_BOOLEAN) || $request->query('is_sisaan') === '1';

        if (!$customerId && !$marketingId) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Validation failed',
                'errors'  => ['customer_id' => ['Pilih Customer atau Marketing terlebih dahulu']],
            ], 422);
        }

        // Ambil qty per grade dari Inspecting (punya kartu proses printing)
        $qtySumByKartu = \DB::table('trn_inspecting as i')
            ->join('inspecting_item as ii', 'ii.inspecting_id', '=', 'i.id')
            ->select(
                'i.kartu_process_printing_id',
                'ii.grade',
                \DB::raw('SUM(ii.qty) as qty_sum'),
                \DB::raw('MIN(i.unit) as unit')
            )
            ->whereIn('i.status', [1, 2, 3, 4, 5])
            ->whereNotNull('i.kartu_process_printing_id')
            ->groupBy('i.kartu_process_printing_id', 'ii.grade')
            ->get()
            ->groupBy('kartu_process_printing_id')
            ->map(function ($rows) {
                $data = [
                    'unit'   => $rows->first()->unit,
                    'grades' => [],
                ];
                foreach ($rows as $row) {
                    $data['grades'][$row->grade] = $row->qty_sum;
                }
                return $data;
            });

        // Ambil qty per grade dari Inspecting MKLBJ (by wo_color_id) berjenis proses wo printing
        $qtyMklbj = \DB::table('inspecting_mkl_bj as im')
            ->join('inspecting_mkl_bj_items as imi', 'imi.inspecting_id', '=', 'im.id')
            ->join('trn_wo as wo', 'wo.id', '=', 'im.wo_id')
            ->join('trn_mo as mo', 'mo.id', '=', 'wo.mo_id')
            ->select(
                'im.wo_color_id',
                'imi.grade',
                \DB::raw('SUM(imi.qty) as qty_sum')
            )
            ->whereIn('im.status', [1, 2, 3, 4])
            ->where('mo.process', 2)
            ->groupBy('im.wo_color_id', 'imi.grade')
            ->get()
            ->groupBy('wo_color_id')
            ->map(function ($rows) {
                $gradeLabels = [
                    1 => 'A',
                    2 => 'B',
                    3 => 'C',
                    4 => 'PK',
                    5 => 'Sample',
                    6 => 'A+',
                    7 => 'A*',
                    'A' => 'A',
                    'B' => 'B',
                    'C' => 'C',
                    'PK' => 'PK',
                    'Sample' => 'Sample',
                    'A_PLUS' => 'A+',
                    'A_ASTERISK' => 'A*',
                ];

                $data = ['grades' => []];
                foreach ($rows as $row) {
                    $label = $gradeLabels[$row->grade] ?? $row->grade;
                    $data['grades'][$label] = ($data['grades'][$label] ?? 0) + $row->qty_sum;
                }
                return $data;
            });

        $moStatuses = $isSisaan ? [2, 3] : [2, 3, 5];
        if (!empty($noWo) || !empty($poNo)) {
            $moStatuses = [2, 3, 5];
        }

        // Ambil data SC dengan relasi MO (process 2), WO, proses
        $scs = Sc::whereHas('mo', function ($query) use ($poNo, $noWo, $woGreige, $moStatuses) {
                $query->whereIn('status', $moStatuses)
                    ->where('process', 2)
                    ->when($poNo, function ($q) use ($poNo) {
                        $q->whereNotNull('no_po')
                        ->where('no_po', 'like', "%{$poNo}%");
                    })
                    ->when($noWo || $woGreige, function ($mq) use ($noWo, $woGreige) {
                        $mq->whereHas('wo', function ($woQuery) use ($noWo, $woGreige) {
                            $woQuery->when($noWo, function ($wq) use ($noWo) {
                                    $wq->whereNotNull('no')
                                    ->where('no', 'like', "%{$noWo}%");
                                })
                                ->when($woGreige, function ($wq) use ($woGreige) {
                                    $wq->whereHas('greige', function ($gq) use ($woGreige) {
                                        $gq->whereRaw('LOWER(nama_kain) LIKE ?', ['%' . strtolower($woGreige) . '%']);
                                    });
                                });
                        });
                    });
            })
            ->with([
                'customer',
                'marketing',
                'mo' => function ($query) use ($poNo, $noWo, $woGreige, $moStatuses) {
                    $query->whereIn('status', $moStatuses)
                        ->where('process', 2)
                        ->when($poNo, function ($q) use ($poNo) {
                            $q->whereNotNull('no_po')
                            ->where('no_po', 'like', "%{$poNo}%");
                        })
                        ->with([
                            'scGreige.greigeGroup',
                            'moColors:id,mo_id,color,qty',
                            'wo' => function ($woQuery) use ($noWo, $woGreige) {
                                $woQuery->when($noWo, function ($wq) use ($noWo) {
                                        $wq->whereNotNull('no')
                                        ->where('no', 'like', "%{$noWo}%");
                                    })
                                    ->when($woGreige, function ($wq) use ($woGreige) {
                                        $wq->whereHas('greige', function ($gq) use ($woGreige) {
                                            $gq->whereRaw('LOWER(nama_kain) LIKE ?', ['%' . strtolower($woGreige) . '%']);
                                        });
                                    })
                                    ->with([
                                        'greige',
                                        'woColor.kartuProsesPrintings.kartuProsesPrintingItem',
                                        'woColor.kartuProsesPrintings.kartuProsesPrintingProcesses.process',
                                        'woColor.moColor',
                                    ]);
                            }
                        ]);
                }
            ])
            ->when($customerId, function ($q) use ($customerId) {
                $q->where('cust_id', $customerId);
            })
            ->when($marketingId, function ($q) use ($marketingId) {
                $q->where('marketing_id', $marketingId);
            })
            ->when(empty($noWo) && empty($poNo), function ($q) use ($startDate, $endDate) {
                $q->whereBetween('date', [$startDate, $endDate]);
            })
            ->get();

        $moIds = $scs->pluck('mo')->flatten()->pluck('id')->filter()->unique()->values()->all();
        $woIds = $scs->pluck('mo')->flatten()->pluck('wo')->flatten()->pluck('id')->filter()->unique()->values()->all();
        $gudangJadiByWoColor = $this->getGudangJadiByWoColor($woIds);

        // Ambil data pengiriman buyer per MO
        $kirimByMo = empty($moIds) ? collect([]) : \DB::table('trn_kirim_buyer as k')
            ->join('trn_kirim_buyer_item as i', 'i.kirim_buyer_id', '=', 'k.id')
            ->whereIn('k.mo_id', $moIds)
            ->groupBy('k.mo_id')
            ->select('k.mo_id', \DB::raw('SUM(i.qty) as total_kirim'))
            ->pluck('total_kirim', 'k.mo_id');

        // Ambil data retur dari pengiriman buyer (gudang jadi) per MO, menambah sisa qty
        $returByMo = empty($moIds) ? collect([]) : \DB::table('trn_retur_buyer as r')
            ->join('trn_retur_buyer_item as ri', 'ri.retur_buyer_id', '=', 'r.id')
            ->whereIn('r.mo_id', $moIds)
            ->where('r.jenis_gudang', 1)
            ->groupBy('r.mo_id')
            ->select('r.mo_id', \DB::raw('SUM(ri.qty) as total_retur'))
            ->pluck('total_retur', 'r.mo_id');

        // Ambil data mutasi ex finish (status = 5) per MO
        $mutasiEfByMo = empty($moIds) ? collect([]) : \DB::table('trn_gudang_jadi as gj')
            ->join('trn_wo as wo', 'wo.id', '=', 'gj.wo_id')
            ->where('gj.status', 5)
            ->whereIn('wo.mo_id', $moIds)
            ->groupBy('wo.mo_id')
            ->select('wo.mo_id', \DB::raw('SUM(gj.qty) as total_mutasi_ef'))
            ->pluck('total_mutasi_ef', 'wo.mo_id');

        // canonical grade keys
        $gradeKeys = ['A','A+','A*','B','C','PK','Sample'];

        // Format hasil group per SC
        $formatted = $scs->map(function ($sc) use ($qtySumByKartu, $qtyMklbj, $gradeKeys, $kirimByMo, $returByMo, $mutasiEfByMo, $isSisaan, $noWo, $woGreige) {
            $moList = collect($sc->mo)->map(function ($mo) use ($qtySumByKartu, $qtyMklbj, $gradeKeys, $kirimByMo, $returByMo, $mutasiEfByMo, $isSisaan, $noWo, $woGreige) {
                // Perhitungan Qty MO target (Yard / Meter)
                $moColorBatch = (float) collect($mo->moColors)->sum('qty');
                $woColorBatch = (float) collect($mo->wo)->flatMap(function ($w) {
                    return $w->woColor ?? [];
                })->sum('qty');
                $totalBatchMo = $moColorBatch > 0 ? $moColorBatch : $woColorBatch;
                $gg = $mo->scGreige ? $mo->scGreige->greigeGroup : null;
                $perBatch = (float) ($gg->qty_per_batch ?? 1);
                $susut = (float) ($gg->nilai_penyusutan ?? 0);
                $priceParam = (int) ($mo->scGreige->price_param ?? 1);
                $targetQtyMo = $totalBatchMo * $perBatch * (1 - ($susut / 100));
                if ($priceParam === 2) {
                    $targetQtyMo *= 1.093613298;
                }
                $kirimBuyer = (float) ($kirimByMo->get($mo->id, 0));
                $mutasiEf   = (float) ($mutasiEfByMo->get($mo->id, 0));
                $totalKirim = $kirimBuyer + $mutasiEf;
                $totalRetur = (float) ($returByMo->get($mo->id, 0));
                $sisaQty = $targetQtyMo - $totalKirim + $totalRetur;

                // Jika menu sisaan: jangan muncul sisaan jika toleransi sisa <= 5% dari target Qty MO (-5% toleransi kirim)
                if ($isSisaan && $targetQtyMo > 0 && ($sisaQty <= ($targetQtyMo * 0.05))) {
                    return null;
                }

                $woList = collect($mo->wo)->map(function ($wo) use ($qtySumByKartu, $qtyMklbj, $gradeKeys, $gudangJadiByWoColor) {
                    $woColors = collect($wo->woColor)->map(function ($woColor) use ($qtySumByKartu, $qtyMklbj, $gradeKeys, $wo, $gudangJadiByWoColor) {
                        // MKLBJ grades for this wo_color
                        $mklbjGrades = $qtyMklbj->get($woColor->id)['grades'] ?? [];

                        // aggregate KP all grades (numeric keys possible)
                        $kpAllGrades = collect($woColor->kartuProsesPrintings)->flatMap(function ($kp) use ($qtySumByKartu) {
                            $qtyData = $qtySumByKartu->get($kp->id, ['grades' => []]);
                            return $qtyData['grades'];
                        })->toArray();

                        // map numeric grade keys to labels and sum KP totals
                        $mapNumToLabel = [
                            1 => 'A',
                            2 => 'B',
                            3 => 'C',
                            4 => 'PK',
                            5 => 'Sample',
                            6 => 'A+',
                            7 => 'A*',
                        ];
                        $combined = [];
                        foreach ($kpAllGrades as $k => $v) {
                            if (is_numeric($k)) {
                                $label = $mapNumToLabel[(int)$k] ?? (string)$k;
                            } else {
                                $label = (string)$k;
                            }
                            $combined[$label] = ($combined[$label] ?? 0) + $v;
                        }
                        // tambah MKLBJ (sekali)
                        foreach ($mklbjGrades as $label => $v) {
                            $combined[$label] = ($combined[$label] ?? 0) + $v;
                        }

                        // normalisasi total_grades agar semua key ada
                        $combinedNormalized = array_fill_keys($gradeKeys, 0);
                        foreach ($gradeKeys as $gk) {
                            if (isset($combined[$gk])) {
                                $combinedNormalized[$gk] = 0 + $combined[$gk];
                            }
                        }

                        // build kartu_proses array: KPI values ONLY
                        $kartuProsesArr = collect($woColor->kartuProsesPrintings)->map(function ($kp) use ($qtySumByKartu, $gradeKeys) {
                            $qtyData = $qtySumByKartu->get($kp->id, ['grades' => [], 'unit' => null]);
                            $unitName = $qtyData['unit'] == 1 ? 'Yard' : ($qtyData['unit'] == 2 ? 'Meter' : null);

                            $qtyGradesPerKP = [
                                'A'   => ($qtyData['grades'][1] ?? 0),
                                'B'   => ($qtyData['grades'][2] ?? 0),
                                'C'   => ($qtyData['grades'][3] ?? 0),
                                'PK'  => ($qtyData['grades'][4] ?? 0),
                                'Sample' => ($qtyData['grades'][5] ?? 0),
                                'A+'  => ($qtyData['grades'][6] ?? 0),
                                'A*'  => ($qtyData['grades'][7] ?? 0),
                            ];

                            return [
                                'no'   => $kp->nomor_kartu ?? $kp->no,
                                'date' => $kp->date,
                                'berat' => $kp->berat,
                                'lebar' => $kp->lebar,
                                'approved' => $kp->approved_at,
                                'qty_sum_terima' => $qtyGradesPerKP,
                                'unit' => $unitName,
                                'items' => collect($kp->kartuProsesPrintingItem)->map(function ($item) {
                                    return [
                                        'panjang_m' => $item->panjang_m,
                                    ];
                                }),
                                'panjang_greige' => collect($kp->kartuProsesPrintingItem)->sum('panjang_m'),
                                'processes' => collect($kp->kartuProsesPrintingProcesses)
                                    ->map(function ($process) {
                                        $decoded = json_decode($process->value, true);
                                        $tanggal = $decoded['tanggal'] ?? null;
                                        if (!$tanggal && isset($decoded['pengulangan']) && is_array($decoded['pengulangan'])) {
                                            foreach (array_reverse($decoded['pengulangan']) as $p) {
                                                if (!empty($p['data']['tanggal'])) {
                                                    $tanggal = $p['data']['tanggal'];
                                                    break;
                                                }
                                            }
                                        }
                                        return [
                                            'process_id'   => $process->process_id,
                                            'process_name' => optional($process->process)->nama_proses,
                                            'value'        => $tanggal,
                                            'note'         => $process->note,
                                        ];
                                    })
                                    ->values(),
                            ];
                        })->values();

                        // Jika ada MKLBJ (nilai > 0), append 1 MKLBJ row
                        $hasMklbj = false;
                        foreach ($mklbjGrades as $v) {
                            if ((float)$v > 0) { $hasMklbj = true; break; }
                        }

                        if ($hasMklbj) {
                            $mklbjNormalized = array_fill_keys($gradeKeys, 0);
                            foreach ($gradeKeys as $gk) {
                                if (isset($mklbjGrades[$gk])) {
                                    $mklbjNormalized[$gk] = 0 + $mklbjGrades[$gk];
                                }
                            }
                            $kartuProsesArr->push((object)[
                                'no' => 'INS',
                                'date' => null,
                                'berat' => null,
                                'lebar' => null,
                                'approved' => null,
                                'qty_sum_terima' => $mklbjNormalized,
                                'unit' => null,
                                'items' => collect([]),
                                'panjang_greige' => 0,
                                'processes' => [],
                                'is_mklbj' => true,
                            ]);
                        }

                        if ($kartuProsesArr->isEmpty()) {
                            $kartuProsesArr = collect([ (object)[
                                'no' => null,
                                'date' => null,
                                'berat' => null,
                                'lebar' => null,
                                'approved' => null,
                                'qty_sum_terima' => array_fill_keys($gradeKeys, 0),
                                'unit' => null,
                                'items' => collect([]),
                                'panjang_greige' => 0,
                                'processes' => [],
                            ] ]);
                        }

                        $colorName = optional($woColor->moColor)->color;
                        $gjInfo = $this->formatGudangJadiInfo($gudangJadiByWoColor, $wo->id, $colorName);

                        return [
                            'qty'   => $woColor->qty,
                            'color' => $colorName,
                            'kartu_proses' => $kartuProsesArr->values(),
                            'mklbj'        => $mklbjGrades,
                            'total_grades' => $combinedNormalized,
                            'gudang_jadi_qty'   => $gjInfo['qty'],
                            'gudang_jadi_dates' => $gjInfo['dates'],
                        ];
                    })->values();

                    return [
                        'wo_no'     => $wo->no,
                        'wo_date'   => $wo->date,
                        'wo_greige' => optional($wo->greige)->nama_kain,
                        'wo_colors' => $woColors,
                    ];
                })->filter(function ($wo) {
                    return count($wo['wo_colors']) > 0;
                })->values();

                // Jika sedang filter no_wo / wo_greige, dan woList kosong, skip MO ini
                if (($noWo || $woGreige) && count($woList) === 0) {
                    return null;
                }

                // Jika MO belum punya WO (dan tidak sedang filter WO/Greige), tampilkan baris placeholder dari moColors
                if (count($woList) === 0 && empty($noWo) && empty($woGreige)) {
                    $emptyKp = (object)[
                        'no' => null,
                        'date' => null,
                        'berat' => null,
                        'lebar' => null,
                        'approved' => null,
                        'qty_sum_terima' => array_fill_keys($gradeKeys, 0),
                        'unit' => null,
                        'items' => collect([]),
                        'panjang_greige' => 0,
                        'processes' => [],
                    ];

                    $moColorsFallback = collect($mo->moColors)->map(function ($mc) use ($emptyKp, $gradeKeys) {
                        return [
                            'qty'          => $mc->qty,
                            'color'        => $mc->color ?: '-',
                            'kartu_proses' => [clone $emptyKp],
                            'mklbj'        => [],
                            'total_grades' => array_fill_keys($gradeKeys, 0),
                            'gudang_jadi_qty'   => 0,
                            'gudang_jadi_dates' => [],
                        ];
                    })->values();

                    if ($moColorsFallback->isEmpty()) {
                        $moColorsFallback = collect([[
                            'qty'          => 0,
                            'color'        => '-',
                            'kartu_proses' => [clone $emptyKp],
                            'mklbj'        => [],
                            'total_grades' => array_fill_keys($gradeKeys, 0),
                            'gudang_jadi_qty'   => 0,
                            'gudang_jadi_dates' => [],
                        ]]);
                    }

                    $woList = [[
                        'wo_no'     => '-',
                        'wo_date'   => null,
                        'wo_greige' => optional(optional($mo->scGreige)->greigeGroup)->nama_kain ?? '-',
                        'wo_colors' => $moColorsFallback,
                    ]];
                }

                return [
                    'mo_id'             => $mo->id,
                    'mo_no'             => $mo->no ?: '-',
                    'mo_date'           => $mo->date,
                    'mo_po'             => $mo->no_po,
                    'target_qty_mo'     => round($targetQtyMo, 2),
                    'total_kirim_buyer' => round($totalKirim, 2),
                    'total_kirim_murni' => round($kirimBuyer, 2),
                    'total_mutasi_ef'   => round($mutasiEf, 2),
                    'total_retur_buyer' => round($totalRetur, 2),
                    'sisa_qty'          => round(max(0, $targetQtyMo - $totalKirim + $totalRetur), 2),
                    'wo_list'           => $woList,
                ];
            })->filter()->values();

            if ($moList->isEmpty()) {
                return null;
            }

            return [
                'sc_no'          => $sc->no,
                'sc_date'        => $sc->date,
                'customer_id'    => $sc->cust_id,
                'customer_name'  => optional($sc->customer)->name ?? '-',
                'marketing_id'   => $sc->marketing_id,
                'marketing_name' => optional($sc->marketing)->full_name ?? (optional($sc->marketing)->username ?? '-'),
                'mo_list'        => $moList,
            ];
        })->filter()->values();

        return response()->json([
            'status' => 'success',
            'data'   => [
                'grouped_outstanding_items' => $formatted,
            ],
        ]);
    }

    public function followSc(Request $request)
    {
        // 1️⃣ Validasi input
        $validator = Validator::make($request->all(), [
            'customer_id'  => 'nullable|numeric',
            'marketing_id' => 'nullable|numeric',
            'start_date'  => 'required|date',
            'end_date'    => 'required|date',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Validation failed',
                'errors'  => $validator->errors(),
            ], 422);
        }

        // 2️⃣ Ambil input
        $validated  = $validator->validated();
        $customerId = $validated['customer_id'];
        $startDate  = $validated['start_date'];
        $endDate    = $validated['end_date'];

        // 3️⃣ Ambil data SC + relasi
        $sc = Sc::select('id', 'no')
                ->where('cust_id', $customerId)
                ->where('status', 5) // SC status 5
                ->whereBetween('date', [$startDate, $endDate])
                ->where(function ($q) {
                    //  ⬇️ tambahan kondisi MO status 3
                    $q->doesntHave('mo', 'and', function ($query) {
                        $query->where('status', 3); // exclude MO status 3
                    })
                    ->orDoesntHave('moColors')
                    ->orWhereDoesntHave('moColors.woColor');
                })
                ->with([
                    'scGreiges:id,sc_id,greige_group_id,qty',
                    'scGreiges.greigeGroup:id,nama_kain'
                ])
                ->get();

        // 4️⃣ Group data berdasarkan no_sc
        $grouped = [];
        foreach ($sc as $item) {
            foreach ($item->scGreiges as $greige) {
                $no_sc = $item->no;

                if (!isset($grouped[$no_sc])) {
                    $grouped[$no_sc] = [
                        'no_sc' => $no_sc,
                        'nama_greige' => [],
                    ];
                }

                $grouped[$no_sc]['nama_greige'][] = [
                    'nama_kain' => $greige->greigeGroup->nama_kain ?? null,
                    'qty' => number_format((float)$greige->qty, 2, ',', ''),
                ];
            }
        }

        // ubah associative array jadi indexed array
        $data = array_values($grouped);

        // 5️⃣ Return JSON
        return response()->json([
            'status' => 'success',
            'data'   => $data,
        ]);
    }


    public function kirimBuyer(Request $request)
    {
        $query = $request->query();

        // === 1️⃣ Validasi ===
        $validator = Validator::make($query, [
            'customer_id' => 'nullable|numeric',
            'start_date'  => 'nullable|date',
            'end_date'    => 'nullable|date',
            'po_no'       => 'nullable|string',
            'no_wo'       => 'nullable|string',
            'wo_greige'   => 'nullable|string',
            'sc_no'       => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Validation failed',
                'errors'  => $validator->errors(),
            ], 422);
        }

        // === 2️⃣ Ambil parameter ===
        $v = $validator->validated();
        $customerId = $v['customer_id'] ?? null;
        $startDate  = $v['start_date']  ?? null;
        $endDate    = $v['end_date']    ?? null;
        $poNo       = $v['po_no']       ?? null;
        $noWo       = $v['no_wo']       ?? null;
        $woGreige   = $v['wo_greige']   ?? null;
        $scNo       = $v['sc_no']       ?? null;

        // === 3️⃣ Ambil SC beserta relasi ===
        $scs = Sc::with([
            'scGreiges.greigeGroup',
            'mo' => function ($query) use ($poNo, $noWo, $woGreige) {
                $query->whereIn('status', [3, 5])
                    ->whereIn('process', [1, 2])
                    ->when($poNo, function ($q) use ($poNo) {
                        $q->where('no_po', 'like', '%'.$poNo.'%');
                    })
                    ->with([
                        'wo' => function ($woQuery) use ($noWo, $woGreige) {
                            $woQuery
                                ->when($noWo, function ($q) use ($noWo) {
                                    $q->where('no', 'like', '%'.$noWo.'%');
                                })
                                ->when($woGreige, function ($q) use ($woGreige) {
                                    $q->whereHas('greige', function ($g) use ($woGreige) {
                                        $g->whereRaw('LOWER(nama_kain) LIKE ?', ['%'.strtolower($woGreige).'%']);
                                    });
                                })
                                ->with(['greige', 'woColor.moColor']);
                        }
                    ]);
            }
        ])
        ->when($customerId, function ($q) use ($customerId) {
            $q->where('cust_id', $customerId);
        })
        ->when($scNo, function ($q) use ($scNo) {
            $q->where('no', 'like', '%'.$scNo.'%');
        })
        ->when($startDate && $endDate, function ($q) use ($startDate, $endDate) {
            $q->whereBetween('date', [$startDate, $endDate]);
        })
        ->get();

        // === 4️⃣ Gudang Jadi Summary ===
        $gradeLabels = [
            1=>'A',2=>'B',3=>'C',4=>'PK',5=>'Sample',6=>'A+',7=>'A*',
            'A'=>'A','B'=>'B','C'=>'C','PK'=>'PK','Sample'=>'Sample',
            'A_PLUS'=>'A+','A_ASTERISK'=>'A*'
        ];

        $gudang = \DB::table('trn_gudang_jadi')
            ->selectRaw('wo_id, TRIM(UPPER(color)) as color, grade, SUM(qty) as total_qty')
            ->where('status', 1)
            ->groupBy('wo_id', 'color', 'grade')
            ->get();

        $gudangSummary = $gudang->groupBy(function ($r) {
            return $r->wo_id.'|'.$r->color;
        })->map(function ($rows) use ($gradeLabels) {
            $gradeKeys = ['A','A+','A*','B','C','PK','Sample'];
            $tot = array_fill_keys($gradeKeys, 0.0);
            foreach ($rows as $r) {
                $label = $gradeLabels[$r->grade] ?? $r->grade;
                $tot[$label] = ($tot[$label] ?? 0) + (float) $r->total_qty;
            }
            $tot['Total'] = array_sum($tot);
            return $tot;
        });

        // === 5️⃣ Kirim Buyer Summary (hanya pengiriman yang sudah Posted: status = 2) ===
        $kirimRaw = \DB::table('trn_kirim_buyer_item as i')
            ->join('trn_gudang_jadi as g', 'i.stock_id', '=', 'g.id')
            ->join('trn_kirim_buyer as k', 'i.kirim_buyer_id', '=', 'k.id')
            ->join('trn_kirim_buyer_header as h', 'k.header_id', '=', 'h.id')
            ->selectRaw('g.wo_id, TRIM(UPPER(g.color)) as color, g.unit, h.date as tgl_kirim, SUM(i.qty) as qty_kirim')
            ->where('h.status', 2)
            ->whereNotNull('g.color')
            ->groupBy('g.wo_id', 'g.color', 'g.unit', 'h.date')
            ->get();

        $unitLabels = [1 => 'Yard', 2 => 'Meter', 3 => 'Pcs', 4 => 'Kilogram'];

        $kirimSummary = $kirimRaw->groupBy(function ($r) {
            return $r->wo_id.'|'.$r->color;
        })->map(function ($rows) use ($unitLabels) {
            $first = $rows->first();
            $unit  = $unitLabels[$first->unit] ?? '-';
            return [
                'unit' => $unit,
                'tgl_kirim_list' => $rows->map(function ($r) {
                    return [
                        'tgl' => \Carbon\Carbon::parse($r->tgl_kirim)->format('d-m-Y'),
                        'qty' => (float) $r->qty_kirim,
                    ];
                })->sortBy('tgl')->values(),
                'total_kirim' => $rows->sum('qty_kirim'),
            ];
        });

        // === 6️⃣ Gabungkan Data ===
        $formatted = $scs->map(function ($sc) use ($gudangSummary, $kirimSummary) {
            $totalQtySc = 0.0;

            if ($sc->scGreiges && $sc->scGreiges->count()) {
                foreach ($sc->scGreiges as $sg) {
                    if (!$sg->greigeGroup) continue;
                    $param = (int) $sg->price_param;
                    if ($param === 1) {
                        $totalQtySc += $sg->getQtyFinish();
                    } elseif ($param === 2) {
                        $totalQtySc += $sg->getQtyFinishToYard();
                    } else {
                        $totalQtySc += (float) $sg->qty;
                    }
                }
            }

            return [
                'sc_no'        => $sc->no,
                'sc_date'      => $sc->date,
                'total_qty_sc' => round($totalQtySc, 2),
                'mo_list'      => $sc->mo->map(function ($mo) use ($gudangSummary, $kirimSummary) {
                    return [
                        'mo_id'   => $mo->id,
                        'mo_no'   => $mo->no,
                        'mo_po'   => $mo->no_po,
                        'process' => $mo->process,
                        'wo_list' => $mo->wo->map(function ($wo) use ($gudangSummary, $kirimSummary) {
                            return [
                                'wo_no'     => $wo->no,
                                'wo_date'   => $wo->date,
                                'wo_greige' => optional($wo->greige)->nama_kain,
                                'wo_colors' => collect($wo->woColor)->map(function ($wc) use ($wo, $gudangSummary, $kirimSummary) {
                                    $color = strtoupper(trim(optional($wc->moColor)->color));
                                    $key   = $wo->id.'|'.$color;
                                    return [
                                        'color'          => $color,
                                        'qty'            => (float) $wc->qty,
                                        'gudang_jadi'    => $gudangSummary[$key] ?? [],
                                        'tgl_kirim_list' => $kirimSummary[$key]['tgl_kirim_list'] ?? [],
                                        'total_kirim'    => $kirimSummary[$key]['total_kirim'] ?? 0,
                                        'unit'           => $kirimSummary[$key]['unit'] ?? '-',
                                    ];
                                })->values(),
                            ];
                        })->values(),
                    ];
                })->values(),
            ];
        });

        // === 7️⃣ Return JSON ===
        return response()->json([
            'status' => 'success',
            'data'   => ['grouped_outstanding_items' => $formatted],
        ]);
    }




    /**
     * Dapatkan user yang sedang login dari header Authorization
     */
    protected function getAuthenticatedUser(?Request $request = null)
    {
        $request = $request ?: request();
        $authHeader = $request->header('Authorization', '');
        $token = trim(str_replace('Bearer ', '', $authHeader));

        if (empty($token)) {
            return null;
        }

        // 1. Ekstrak 'sub' dari JWT token jika ada
        $parts = explode('.', $token);
        if (count($parts) === 3) {
            $payloadJson = base64_decode(strtr($parts[1], '-_', '+/'));
            if ($payloadJson) {
                $payload = json_decode($payloadJson, true);
                if (isset($payload['sub']) && is_numeric($payload['sub'])) {
                    $user = User::find((int)$payload['sub']);
                    if ($user) return $user;
                }
            }
        }

        // 2. Fallback: Cari di tabel user berdasarkan verification_token
        try {
            $user = User::where('verification_token', $token)->first();
            if ($user) return $user;
        } catch (\Throwable $e) {}

        return null;
    }

    /**
     * Close manual MO oleh marketing yang bersangkutan atau manager/admin
     */
    public function closeMo(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'mo_id' => 'required|numeric',
            'note'  => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Validasi gagal',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $moId = $request->input('mo_id');
        $note = trim($request->input('note')) ?: 'Close manual, Qty Sudah terpenuhi';

        $mo = Mo::select('id', 'sc_id', 'no', 'status')->find($moId);
        if (!$mo) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Data MO tidak ditemukan',
            ], 404);
        }

        // Dapatkan user yang sedang login
        $user = $this->getAuthenticatedUser($request);
        if (!$user) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Sesi login tidak valid atau telah berakhir. Silakan login kembali.',
            ], 401);
        }

        // Cek marketing bersangkutan langsung via query ringan trn_sc
        $scData = DB::table('trn_sc')
            ->leftJoin('user', 'trn_sc.marketing_id', '=', 'user.id')
            ->where('trn_sc.id', $mo->sc_id)
            ->select('trn_sc.marketing_id', 'user.full_name', 'user.username')
            ->first();

        $marketingId = $scData ? $scData->marketing_id : null;
        $marketingName = $scData ? ($scData->full_name ?: ($scData->username ?: 'Marketing')) : 'Marketing';

        // Cek apakah user adalah marketing yang bersangkutan atau manager/admin
        $isMarketingBersangkutan = ((int)$user->id === (int)$marketingId);
        $userRoles = DB::table('auth_assignment')->where('user_id', (string)$user->id)->pluck('item_name')->toArray();
        $privilegedRoles = ['Developer', 'Super Admin', 'Direktur Marketing', 'Manager Marketing'];
        $isPrivileged = !empty(array_intersect($userRoles, $privilegedRoles));

        if (!$isMarketingBersangkutan && !$isPrivileged) {
            return response()->json([
                'status'  => 'error',
                'message' => "Anda tidak memiliki izin untuk close MO ini. Hanya marketing yang bersangkutan ({$marketingName}) atau manager yang berhak melakukan close manual.",
            ], 403);
        }

        DB::beginTransaction();
        try {
            $now = time();

            // Update trn_mo (status 5 = Closed)
            $mo->status = 5;
            $mo->closed_at = $now;
            $mo->closed_by = (int)$user->id;
            $mo->closed_note = $note;
            $mo->updated_at = $now;
            $mo->updated_by = (int)$user->id;
            $mo->save();

            // Hanya update trn_mo saja (tidak mengubah status trn_wo)

            DB::commit();

            return response()->json([
                'status'  => 'success',
                'message' => "MO {$mo->no} berhasil di-close manual.",
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'status'  => 'error',
                'message' => 'Gagal melakukan close manual: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Buka kembali (reopen) MO yang sebelumnya di-close
     */
    public function reopenMo(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'mo_id' => 'required|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Validasi gagal',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $moId = $request->input('mo_id');
        $mo = Mo::with('sc.marketing')->find($moId);
        if (!$mo) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Data MO tidak ditemukan',
            ], 404);
        }

        $user = $this->getAuthenticatedUser($request);
        if (!$user) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Sesi login tidak valid atau telah berakhir',
            ], 401);
        }

        $marketingId = optional($mo->sc)->marketing_id;
        $marketingName = optional(optional($mo->sc)->marketing)->full_name ?? (optional(optional($mo->sc)->marketing)->username ?? 'Marketing');

        $isMarketingBersangkutan = ((int)$user->id === (int)$marketingId);
        $userRoles = DB::table('auth_assignment')->where('user_id', (string)$user->id)->pluck('item_name')->toArray();
        $privilegedRoles = ['Developer', 'Super Admin', 'Direktur Marketing', 'Manager Marketing'];
        $isPrivileged = !empty(array_intersect($userRoles, $privilegedRoles));

        if (!$isMarketingBersangkutan && !$isPrivileged) {
            return response()->json([
                'status'  => 'error',
                'message' => "Anda tidak memiliki izin untuk membuka kembali MO ini. Hanya marketing yang bersangkutan ({$marketingName}) atau manager yang berhak.",
            ], 403);
        }

        DB::beginTransaction();
        try {
            $now = time();
            $mo->status = 3; // active in trn_mo
            $mo->closed_at = null;
            $mo->closed_by = null;
            $mo->closed_note = null;
            $mo->updated_at = $now;
            $mo->updated_by = (int)$user->id;
            $mo->save();

            // Hanya update trn_mo saja (tidak mengubah status trn_wo)

            DB::commit();

            return response()->json([
                'status'  => 'success',
                'message' => "MO {$mo->no} berhasil dibuka kembali.",
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'status'  => 'error',
                'message' => 'Gagal membuka kembali MO: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get Sales Contract list filtered by type (export / lokal), date range, customer, marketing, status, etc.
     * Includes aggregated totals (total meter, total yard, total amount) for the selected date range.
     */
    public function salesContract(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'tipe_kontrak' => 'nullable|numeric|in:1,2',
            'start_date'   => 'nullable|date',
            'end_date'     => 'nullable|date',
            'customer_id'  => 'nullable|numeric',
            'marketing_id' => 'nullable|numeric',
            'status'       => 'nullable|numeric',
            'sc_no'        => 'nullable|string',
            'po_no'        => 'nullable|string',
            'search'       => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Validasi gagal',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $tipeKontrak = $request->input('tipe_kontrak');
        $startDate   = $request->input('start_date');
        $endDate     = $request->input('end_date');
        $customerId  = $request->input('customer_id');
        $marketingId = $request->input('marketing_id');
        $status      = $request->input('status');
        $scNo        = trim($request->input('sc_no', ''));
        $poNo        = trim($request->input('po_no', ''));
        $search      = trim($request->input('search', ''));

        $query = Sc::with([
            'customer:id,cust_no,name,telp,address,cp_name,cp_phone',
            'marketing:id,username,full_name',
            'scGreiges.greigeGroup',
        ])
        ->when($tipeKontrak, function ($q) use ($tipeKontrak) {
            $q->where('tipe_kontrak', (int)$tipeKontrak);
        })
        ->when($startDate && $endDate, function ($q) use ($startDate, $endDate) {
            $q->whereBetween('date', [$startDate, $endDate]);
        })
        ->when($startDate && !$endDate, function ($q) use ($startDate) {
            $q->where('date', '>=', $startDate);
        })
        ->when(!$startDate && $endDate, function ($q) use ($endDate) {
            $q->where('date', '<=', $endDate);
        })
        ->when($customerId, function ($q) use ($customerId) {
            $q->where('cust_id', (int)$customerId);
        })
        ->when($marketingId, function ($q) use ($marketingId) {
            $q->where('marketing_id', (int)$marketingId);
        })
        ->when($status !== null && $status !== '', function ($q) use ($status) {
            $q->where('status', (int)$status);
        })
        ->when(!empty($scNo), function ($q) use ($scNo) {
            $q->where('no', 'like', "%{$scNo}%");
        })
        ->when(!empty($poNo), function ($q) use ($poNo) {
            $q->where('no_po', 'like', "%{$poNo}%");
        })
        ->when(!empty($search), function ($q) use ($search) {
            $q->where(function ($sub) use ($search) {
                $sub->where('no', 'like', "%{$search}%")
                    ->orWhere('no_po', 'like', "%{$search}%")
                    ->orWhere('destination', 'like', "%{$search}%")
                    ->orWhere('consignee_name', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($cq) use ($search) {
                        $cq->where('name', 'like', "%{$search}%")
                           ->orWhere('cust_no', 'like', "%{$search}%");
                    });
            });
        })
        ->orderBy('date', 'desc')
        ->orderBy('id', 'desc');

        $scRecords = $query->get();

        $overallTotalSc = $scRecords->count();
        $overallMeter = 0.0;
        $overallYard = 0.0;
        $overallAmountIdr = 0.0;
        $overallAmountUsd = 0.0;
        $statusCounts = [
            'draft'     => 0,
            'disetujui' => 0,
            'closed'    => 0,
            'batal'     => 0,
            'other'     => 0,
        ];

        $formatted = $scRecords->map(function ($sc) use (
            &$overallMeter,
            &$overallYard,
            &$overallAmountIdr,
            &$overallAmountUsd,
            &$statusCounts
        ) {
            $scMeter = 0.0;
            $scYard = 0.0;
            $scAmount = 0.0;

            $currencyId = (int) ($sc->currency ?? 1);
            $currencyCode = $currencyId === 2 ? 'USD' : 'IDR';
            $currencySymbol = $currencyId === 2 ? '$' : 'Rp';

            $items = collect($sc->scGreiges)->map(function ($g) use (
                &$scMeter,
                &$scYard,
                &$scAmount
            ) {
                $meter = round((float) $g->getQtyFinish(), 2);
                $yard = round((float) $g->getQtyFinishToYard(), 2);
                $param = (int) ($g->price_param ?? 1); // 1 = Meter, 2 = Yard
                $unitPrice = (float) ($g->unit_price ?? 0);

                $lineAmount = ($param === 2) ? round($yard * $unitPrice, 2) : round($meter * $unitPrice, 2);

                $scMeter += $meter;
                $scYard += $yard;
                $scAmount += $lineAmount;

                return [
                    'id'                => $g->id,
                    'greige_group_id'   => $g->greige_group_id,
                    'nama_kain'         => optional($g->greigeGroup)->nama_kain ?? ($g->artikel_sc ?: '-'),
                    'artikel_sc'        => $g->artikel_sc,
                    'merek'             => $g->merek ?: '-',
                    'grade'             => $g->grade,
                    'piece_length'      => $g->piece_length ?: '-',
                    'unit_price'        => $unitPrice,
                    'price_param'       => $param,
                    'price_param_label' => $param === 2 ? 'Yard' : 'Meter',
                    'qty_batch'         => (float) $g->qty,
                    'qty_finish_meter'  => $meter,
                    'qty_finish_yard'   => $yard,
                    'total_price'       => $lineAmount,
                    'note'              => $g->note,
                    'closed'            => (bool) $g->closed,
                ];
            });

            $overallMeter += $scMeter;
            $overallYard += $scYard;
            if ($currencyId === 2) {
                $overallAmountUsd += $scAmount;
            } else {
                $overallAmountIdr += $scAmount;
            }

            $scStatus = (int) $sc->status;
            switch ($scStatus) {
                case 1:
                    $statusCounts['draft']++;
                    $statusLabel = 'Draft';
                    $statusBadge = 'secondary';
                    break;
                case 5:
                    $statusCounts['disetujui']++;
                    $statusLabel = 'Disetujui';
                    $statusBadge = 'success';
                    break;
                case 6:
                    $statusCounts['batal']++;
                    $statusLabel = 'Batal';
                    $statusBadge = 'danger';
                    break;
                case 7:
                    $statusCounts['closed']++;
                    $statusLabel = 'Closed';
                    $statusBadge = 'dark';
                    break;
                default:
                    $statusCounts['other']++;
                    $statusLabel = 'Status ' . $scStatus;
                    $statusBadge = 'info';
                    break;
            }

            $mktName = optional($sc->marketing)->full_name ?: (optional($sc->marketing)->username ?: '-');
            $custName = optional($sc->customer)->name ?: '-';

            return [
                'id'                    => $sc->id,
                'no'                    => $sc->no,
                'tipe_kontrak'          => (int) $sc->tipe_kontrak,
                'tipe_kontrak_label'    => ((int) $sc->tipe_kontrak === 2) ? 'Export' : 'Lokal',
                'date'                  => $sc->date,
                'no_po'                 => $sc->no_po ?: '-',
                'cust_id'               => $sc->cust_id,
                'customer_name'         => $custName,
                'customer_code'         => optional($sc->customer)->cust_no ?: '-',
                'marketing_id'          => $sc->marketing_id,
                'marketing_name'        => $mktName,
                'destination'           => $sc->destination ?: '-',
                'delivery_date'         => $sc->delivery_date,
                'due_date'              => $sc->due_date,
                'pmt_term'              => $sc->pmt_term,
                'pmt_method'            => $sc->pmt_method ?: '-',
                'currency'              => $currencyId,
                'currency_code'         => $currencyCode,
                'currency_symbol'       => $currencySymbol,
                'status'                => $scStatus,
                'status_label'          => $statusLabel,
                'status_badge'          => $statusBadge,
                'consignee_name'        => $sc->consignee_name ?: '-',
                'buyer_name_in_invoice' => $sc->buyer_name_in_invoice ?: '-',
                'packing'               => $sc->packing ?: '',
                'note'                  => $sc->note ?: '',
                'total_meter'           => round($scMeter, 2),
                'total_yard'            => round($scYard, 2),
                'total_amount'          => round($scAmount, 2),
                'items_count'           => $items->count(),
                'items'                 => $items,
            ];
        });

        return response()->json([
            'status' => 'success',
            'data'   => [
                'scs'     => $formatted,
                'summary' => [
                    'total_sc'           => $overallTotalSc,
                    'total_meter'        => round($overallMeter, 2),
                    'total_yard'         => round($overallYard, 2),
                    'total_amount_idr'   => round($overallAmountIdr, 2),
                    'total_amount_usd'   => round($overallAmountUsd, 2),
                    'status_counts'      => $statusCounts,
                ],
            ],
        ]);
    }

    /**
     * Endpoint Data Marketing Order (MO)
     * Menampilkan daftar MO dengan filter lengkap, rincian warna/batch, volume meter & yard, pengiriman & sisa qty,
     * serta ringkasan akumulasi seluruh data (KPI summary cards).
     */
    public function marketingOrder(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'process'      => 'nullable|numeric|in:1,2',
            'tipe_kontrak' => 'nullable|numeric|in:1,2',
            'start_date'   => 'nullable|date',
            'end_date'     => 'nullable|date',
            'customer_id'  => 'nullable|numeric',
            'marketing_id' => 'nullable|numeric',
            'status'       => 'nullable|numeric',
            'mo_no'        => 'nullable|string',
            'sc_no'        => 'nullable|string',
            'po_no'        => 'nullable|string',
            'search'       => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Validasi gagal',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $process     = $request->input('process');
        $tipeKontrak = $request->input('tipe_kontrak');
        $startDate   = $request->input('start_date');
        $endDate     = $request->input('end_date');
        $customerId  = $request->input('customer_id');
        $marketingId = $request->input('marketing_id');
        $status      = $request->input('status');
        $moNo        = trim($request->input('mo_no', ''));
        $scNo        = trim($request->input('sc_no', ''));
        $poNo        = trim($request->input('po_no', ''));
        $search      = trim($request->input('search', ''));

        $query = Mo::with([
            'sc:id,cust_id,marketing_id,no,date,tipe_kontrak,no_po,currency',
            'sc.customer:id,cust_no,name,telp,address,cp_name,cp_phone',
            'sc.marketing:id,username,full_name',
            'scGreige:id,greige_group_id,process,price_param,unit_price,lebar_kain,merek',
            'scGreige.greigeGroup:id,nama_kain,unit,qty_per_batch,nilai_penyusutan',
            'moColors:id,mo_id,color,qty',
            'wo' => function ($woQuery) {
                $woQuery->select('id', 'mo_id', 'no', 'date', 'status')
                    ->with([
                        'woColor' => function ($wcQuery) {
                            $wcQuery->select('id', 'wo_id', 'mo_color_id', 'qty')
                                ->with('moColor:id,color');
                        }
                    ]);
            },
            'approval:id,username,full_name',
            'closedBy:id,username,full_name',
            'batalBy:id,username,full_name',
            'createdBy:id,username,full_name',
        ])
        ->when($process, function ($q) use ($process) {
            $q->where('process', (int)$process);
        })
        ->when($tipeKontrak, function ($q) use ($tipeKontrak) {
            $q->whereHas('sc', function ($sq) use ($tipeKontrak) {
                $sq->where('tipe_kontrak', (int)$tipeKontrak);
            });
        })
        ->when($startDate && $endDate, function ($q) use ($startDate, $endDate) {
            $q->whereBetween('date', [$startDate, $endDate]);
        })
        ->when($startDate && !$endDate, function ($q) use ($startDate) {
            $q->where('date', '>=', $startDate);
        })
        ->when(!$startDate && $endDate, function ($q) use ($endDate) {
            $q->where('date', '<=', $endDate);
        })
        ->when($customerId, function ($q) use ($customerId) {
            $q->whereHas('sc', function ($sq) use ($customerId) {
                $sq->where('cust_id', (int)$customerId);
            });
        })
        ->when($marketingId, function ($q) use ($marketingId) {
            $q->whereHas('sc', function ($sq) use ($marketingId) {
                $sq->where('marketing_id', (int)$marketingId);
            });
        })
        ->when($status !== null && $status !== '', function ($q) use ($status) {
            $q->where('status', (int)$status);
        })
        ->when(!empty($moNo), function ($q) use ($moNo) {
            $q->where('no', 'like', "%{$moNo}%");
        })
        ->when(!empty($scNo), function ($q) use ($scNo) {
            $q->whereHas('sc', function ($sq) use ($scNo) {
                $sq->where('no', 'like', "%{$scNo}%");
            });
        })
        ->when(!empty($poNo), function ($q) use ($poNo) {
            $q->where(function ($sub) use ($poNo) {
                $sub->where('no_po', 'like', "%{$poNo}%")
                    ->orWhereHas('sc', function ($sq) use ($poNo) {
                        $sq->where('no_po', 'like', "%{$poNo}%");
                    });
            });
        })
        ->when(!empty($search), function ($q) use ($search) {
            $q->where(function ($sub) use ($search) {
                $sub->where('no', 'like', "%{$search}%")
                    ->orWhere('no_po', 'like', "%{$search}%")
                    ->orWhere('article', 'like', "%{$search}%")
                    ->orWhere('design', 'like', "%{$search}%")
                    ->orWhereHas('sc', function ($sq) use ($search) {
                        $sq->where('no', 'like', "%{$search}%")
                           ->orWhere('no_po', 'like', "%{$search}%")
                           ->orWhereHas('customer', function ($cq) use ($search) {
                               $cq->where('name', 'like', "%{$search}%")
                                  ->orWhere('cust_no', 'like', "%{$search}%");
                           })
                           ->orWhereHas('marketing', function ($mq) use ($search) {
                               $mq->where('full_name', 'like', "%{$search}%")
                                  ->orWhere('username', 'like', "%{$search}%");
                           });
                    })
                    ->orWhereHas('scGreige.greigeGroup', function ($gq) use ($search) {
                        $gq->where('nama_kain', 'like', "%{$search}%");
                    })
                    ->orWhereHas('moColors', function ($mcq) use ($search) {
                        $mcq->where('color', 'like', "%{$search}%");
                    });
            });
        })
        ->orderBy('date', 'desc')
        ->orderBy('id', 'desc');

        $moRecords = $query->get();

        $moIds = $moRecords->pluck('id')->filter()->unique()->values()->all();

        // 1. Data pengiriman buyer per MO
        $kirimByMo = empty($moIds) ? collect([]) : \DB::table('trn_kirim_buyer as k')
            ->join('trn_kirim_buyer_item as i', 'i.kirim_buyer_id', '=', 'k.id')
            ->whereIn('k.mo_id', $moIds)
            ->groupBy('k.mo_id')
            ->select('k.mo_id', \DB::raw('SUM(i.qty) as total_kirim'))
            ->pluck('total_kirim', 'k.mo_id');

        // 2. Data retur pengiriman buyer per MO
        $returByMo = empty($moIds) ? collect([]) : \DB::table('trn_retur_buyer as r')
            ->join('trn_retur_buyer_item as ri', 'ri.retur_buyer_id', '=', 'r.id')
            ->whereIn('r.mo_id', $moIds)
            ->where('r.jenis_gudang', 1)
            ->groupBy('r.mo_id')
            ->select('r.mo_id', \DB::raw('SUM(ri.qty) as total_retur'))
            ->pluck('total_retur', 'r.mo_id');

        // 3. Data mutasi ex finish (status = 5) per MO
        $mutasiEfByMo = empty($moIds) ? collect([]) : \DB::table('trn_gudang_jadi as gj')
            ->join('trn_wo as wo', 'wo.id', '=', 'gj.wo_id')
            ->where('gj.status', 5)
            ->whereIn('wo.mo_id', $moIds)
            ->groupBy('wo.mo_id')
            ->select('wo.mo_id', \DB::raw('SUM(gj.qty) as total_mutasi_ef'))
            ->pluck('total_mutasi_ef', 'wo.mo_id');

        $overallTotalMo   = $moRecords->count();
        $overallTotalBatch = 0.0;
        $overallMeter     = 0.0;
        $overallYard      = 0.0;
        $overallKirim     = 0.0;
        $overallSisa      = 0.0;
        $statusCounts = [
            'draft'     => 0,
            'diposting' => 0,
            'disetujui' => 0,
            'ditolak'   => 0,
            'closed'    => 0,
            'batal'     => 0,
            'other'     => 0,
        ];
        $processCounts = [
            'dyeing'   => 0,
            'printing' => 0,
            'other'    => 0,
        ];

        $formatted = $moRecords->map(function ($mo) use (
            $kirimByMo,
            $returByMo,
            $mutasiEfByMo,
            &$overallTotalBatch,
            &$overallMeter,
            &$overallYard,
            &$overallKirim,
            &$overallSisa,
            &$statusCounts,
            &$processCounts
        ) {
            $sc = $mo->sc;
            $cust = optional($sc)->customer;
            $mkt = optional($sc)->marketing;
            $greigeGroup = optional($mo->scGreige)->greigeGroup;

            $perBatch = (float) ($greigeGroup->qty_per_batch ?? 1);
            $susut    = (float) ($greigeGroup->nilai_penyusutan ?? 0);
            $unitId   = (int) ($greigeGroup->unit ?? 1); // 1 = Yard, 2 = Meter
            $priceParam = (int) (optional($mo->scGreige)->price_param ?? $unitId);

            // Perhitungan Batch MO
            $colorBatch = (float) collect($mo->moColors)->sum('qty');
            $woBatch = collect($mo->wo)->flatMap(function ($w) {
                return $w->woColor ?? [];
            })->sum('qty');
            $totalBatch = $colorBatch > 0 ? $colorBatch : (float) $woBatch;

            // Target Finish
            $qtyFinish = $totalBatch * $perBatch * (1 - ($susut / 100));

            if ($priceParam === 2) {
                // Price param Yard
                $targetYard = round($qtyFinish, 2);
                $targetMeter = round($qtyFinish / 1.093613298, 2);
            } else {
                // Price param Meter
                $targetMeter = round($qtyFinish, 2);
                $targetYard = round($qtyFinish * 1.093613298, 2);
            }

            // Pengiriman & Sisa Qty
            $kirimBuyer = (float) ($kirimByMo->get($mo->id, 0));
            $mutasiEf   = (float) ($mutasiEfByMo->get($mo->id, 0));
            $totalKirim = $kirimBuyer + $mutasiEf;
            $totalRetur = (float) ($returByMo->get($mo->id, 0));
            $targetQtyMo = ($priceParam === 2) ? $targetYard : $targetMeter;
            $sisaQty = round(max(0, $targetQtyMo - $totalKirim + $totalRetur), 2);

            // Akumulasi summary
            $overallTotalBatch += $totalBatch;
            $overallMeter     += $targetMeter;
            $overallYard      += $targetYard;
            $overallKirim     += $totalKirim;
            $overallSisa      += $sisaQty;

            // Status mapping
            $moStatus = (int) $mo->status;
            switch ($moStatus) {
                case 1:
                    $statusCounts['draft']++;
                    $statusLabel = 'Draft';
                    $statusBadge = 'secondary';
                    break;
                case 2:
                    $statusCounts['diposting']++;
                    $statusLabel = 'Diposting';
                    $statusBadge = 'info';
                    break;
                case 3:
                    $statusCounts['disetujui']++;
                    $statusLabel = 'Disetujui';
                    $statusBadge = 'success';
                    break;
                case 4:
                    $statusCounts['ditolak']++;
                    $statusLabel = 'Ditolak';
                    $statusBadge = 'warning';
                    break;
                case 5:
                    $statusCounts['closed']++;
                    $statusLabel = 'Closed';
                    $statusBadge = 'dark';
                    break;
                case 6:
                    $statusCounts['batal']++;
                    $statusLabel = 'Batal';
                    $statusBadge = 'danger';
                    break;
                default:
                    $statusCounts['other']++;
                    $statusLabel = 'Status ' . $moStatus;
                    $statusBadge = 'secondary';
                    break;
            }

            // Process mapping
            $moProcess = (int) $mo->process;
            if ($moProcess === 1) {
                $processCounts['dyeing']++;
                $processLabel = 'Dyeing';
                $processBadge = 'primary';
            } elseif ($moProcess === 2) {
                $processCounts['printing']++;
                $processLabel = 'Printing';
                $processBadge = 'info';
            } else {
                $processCounts['other']++;
                $processLabel = 'Other';
                $processBadge = 'secondary';
            }

            // Color breakdown items
            $colorItems = collect($mo->moColors)->map(function ($c) use ($perBatch, $susut, $priceParam) {
                $cBatch = (float) $c->qty;
                $cFinish = $cBatch * $perBatch * (1 - ($susut / 100));
                $cMeter = ($priceParam === 2) ? round($cFinish / 1.093613298, 2) : round($cFinish, 2);
                $cYard = ($priceParam === 2) ? round($cFinish, 2) : round($cFinish * 1.093613298, 2);

                return [
                    'id'           => $c->id,
                    'color'        => $c->color,
                    'qty_batch'    => $cBatch,
                    'target_meter' => $cMeter,
                    'target_yard'  => $cYard,
                ];
            });

            // Child WO list
            $woList = collect($mo->wo)->map(function ($w) {
                $wColors = collect($w->woColor)->map(function ($wc) {
                    return [
                        'id'    => $wc->id,
                        'color' => optional($wc->moColor)->color ?: '-',
                        'qty'   => (float) $wc->qty,
                    ];
                });

                $wStatus = (int) $w->status;
                $wStatusLabel = $wStatus === 1 ? 'Draft' : ($wStatus === 2 ? 'Disetujui' : ($wStatus === 3 ? 'Closed' : ($wStatus === 4 ? 'Batal' : 'Status ' . $wStatus)));

                return [
                    'id'           => $w->id,
                    'no'           => $w->no,
                    'date'         => $w->date,
                    'status'       => $wStatus,
                    'status_label' => $wStatusLabel,
                    'total_batch'  => $wColors->sum('qty'),
                    'colors'       => $wColors,
                ];
            });

            $tipeKontrakVal = optional($sc)->tipe_kontrak ? (int)$sc->tipe_kontrak : 1;

            return [
                'id'                 => $mo->id,
                'no'                 => $mo->no ?: '-',
                'date'               => $mo->date,
                'process'            => $moProcess,
                'process_label'      => $processLabel,
                'process_badge'      => $processBadge,
                'sc_id'              => $mo->sc_id,
                'sc_no'              => optional($sc)->no ?: '-',
                'sc_date'            => optional($sc)->date,
                'tipe_kontrak'       => $tipeKontrakVal,
                'tipe_kontrak_label' => $tipeKontrakVal === 2 ? 'Export' : 'Lokal',
                'no_po'              => $mo->no_po ?: (optional($sc)->no_po ?: '-'),
                'cust_id'            => optional($sc)->cust_id,
                'customer_name'      => optional($cust)->name ?: '-',
                'customer_code'      => optional($cust)->cust_no ?: '-',
                'marketing_id'       => optional($sc)->marketing_id,
                'marketing_name'     => optional($mkt)->full_name ?: (optional($mkt)->username ?: '-'),
                'greige_name'        => optional($greigeGroup)->nama_kain ?: '-',
                'lebar_kain'         => optional($mo->scGreige)->lebar_kain ?: '-',
                'merek'              => optional($mo->scGreige)->merek ?: '-',
                'article'            => $mo->article ?: '-',
                'design'             => $mo->design ?: '-',
                'piece_length'       => $mo->piece_length ?: '-',
                'price_param'        => $priceParam,
                'price_param_label'  => $priceParam === 2 ? 'Yard' : 'Meter',
                'total_batch'        => round($totalBatch, 2),
                'target_meter'       => $targetMeter,
                'target_yard'        => $targetYard,
                'target_qty_mo'      => round($targetQtyMo, 2),
                'total_kirim_buyer'  => round($totalKirim, 2),
                'total_kirim_murni'  => round($kirimBuyer, 2),
                'total_mutasi_ef'    => round($mutasiEf, 2),
                'total_retur_buyer'  => round($totalRetur, 2),
                'sisa_qty'           => $sisaQty,
                'est_produksi'       => $mo->est_produksi ?: '-',
                'est_packing'        => $mo->est_packing ?: '-',
                'target_shipment'    => $mo->target_shipment ?: '-',
                'packing_method'     => $mo->packing_method === 2 ? 'DOUBLE FOLDED' : 'SINGLE ROLL',
                'shipping_method'    => $mo->shipping_method === 2 ? 'CARTOON' : ($mo->shipping_method === 3 ? 'LOSE' : 'BALE'),
                'shipping_sorting'   => $mo->shipping_sorting === 2 ? 'ASSORTED' : 'SOLID',
                'plastic'            => $mo->plastic === 1 ? 'VACUM' : 'NON VACUM',
                'arsip'              => $mo->arsip ?: '-',
                'handling'           => $mo->handling ?: '-',
                'no_lab_dip'         => $mo->no_lab_dip ?: '-',
                'note'               => $mo->note ?: '',
                'approval_name'      => optional($mo->approval)->full_name ?: '-',
                'approved_at'        => $mo->approved_at ? date('Y-m-d H:i', $mo->approved_at) : '-',
                'closed_name'        => optional($mo->closedBy)->full_name ?: '-',
                'closed_at'          => $mo->closed_at ? date('Y-m-d H:i', $mo->closed_at) : '-',
                'closed_note'        => $mo->closed_note ?: '',
                'status'             => $moStatus,
                'status_label'       => $statusLabel,
                'status_badge'       => $statusBadge,
                'colors_count'       => $colorItems->count(),
                'colors'             => $colorItems,
                'wo_count'           => $woList->count(),
                'wo_list'            => $woList,
            ];
        });

        return response()->json([
            'status' => 'success',
            'data'   => [
                'mos'     => $formatted,
                'summary' => [
                    'total_mo'         => $overallTotalMo,
                    'total_batch'      => round($overallTotalBatch, 2),
                    'total_meter'      => round($overallMeter, 2),
                    'total_yard'       => round($overallYard, 2),
                    'total_kirim'      => round($overallKirim, 2),
                    'total_sisa'       => round($overallSisa, 2),
                    'status_counts'    => $statusCounts,
                    'process_counts'   => $processCounts,
                ],
            ],
        ]);
    }

    private function getGudangJadiByWoColor(array $woIds)
    {
        if (empty($woIds)) {
            return collect([]);
        }

        return \DB::table('trn_gudang_jadi')
            ->whereIn('wo_id', $woIds)
            ->where('source', '!=', 4) // exclude retur buyer
            ->where('hasil_pemotongan', false)
            ->groupBy('wo_id', \DB::raw('TRIM(UPPER(color))'), 'date')
            ->select(
                'wo_id',
                \DB::raw('TRIM(UPPER(color)) as color_key'),
                'date',
                \DB::raw('SUM(qty) as total_qty')
            )
            ->orderBy('date', 'asc')
            ->get()
            ->groupBy(function ($r) {
                return $r->wo_id . '|' . $r->color_key;
            });
    }

    private function formatGudangJadiInfo($gudangJadiByWoColor, $woId, $colorName)
    {
        $colorKey = strtoupper(trim((string) $colorName));
        $gjRows = $gudangJadiByWoColor->get($woId . '|' . $colorKey, collect([]));
        $gjTotalQty = round((float) $gjRows->sum('total_qty'), 2);
        $gjDates = $gjRows->map(function ($r) {
            return [
                'tgl' => $r->date,
                'qty' => round((float) $r->total_qty, 2),
            ];
        })->values();

        return [
            'qty'   => $gjTotalQty,
            'dates' => $gjDates,
        ];
    }

    /**
     * Statistik Marketing Baru (dibaca dari MO, kecuali status Draft=1 & Batal/Cancel=6)
     * 1. Top 10 Item Greige terbesar
     * 2. Top 10 Buyer terbesar
     * 3. Statistik per Nama Marketing
     */
    public function marketingBaruStatistik(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'start_date'   => 'nullable|date',
            'end_date'     => 'nullable|date',
            'process'      => 'nullable|numeric|in:1,2',
            'tipe_kontrak' => 'nullable|numeric|in:1,2',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Validasi gagal',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $startDate   = $request->input('start_date');
        $endDate     = $request->input('end_date');
        $process     = $request->input('process');
        $tipeKontrak = $request->input('tipe_kontrak');

        $rows = \DB::table('trn_mo as mo')
            ->leftJoin('trn_sc as sc', 'sc.id', '=', 'mo.sc_id')
            ->leftJoin('mst_customer as cust', 'cust.id', '=', 'sc.cust_id')
            ->leftJoin('user as mkt', 'mkt.id', '=', 'sc.marketing_id')
            ->leftJoin('trn_sc_greige as sg', 'sg.id', '=', 'mo.sc_greige_id')
            ->leftJoin('mst_greige_group as gg', 'gg.id', '=', 'sg.greige_group_id')
            ->leftJoin(\DB::raw('(SELECT mo_id, SUM(qty) AS batch_qty FROM trn_mo_color GROUP BY mo_id) as mcb'), 'mcb.mo_id', '=', 'mo.id')
            ->leftJoin(\DB::raw('(SELECT w.mo_id, SUM(wc.qty) AS batch_qty FROM trn_wo w INNER JOIN trn_wo_color wc ON wc.wo_id = w.id GROUP BY w.mo_id) as wcb'), 'wcb.mo_id', '=', 'mo.id')
            ->whereNotIn('mo.status', [1, 6]) // Kecuali Draft (1) dan Batal/Cancel (6)
            ->when($process, function ($q) use ($process) {
                $q->where('mo.process', (int) $process);
            })
            ->when($tipeKontrak, function ($q) use ($tipeKontrak) {
                $q->where('sc.tipe_kontrak', (int) $tipeKontrak);
            })
            ->when($startDate && $endDate, function ($q) use ($startDate, $endDate) {
                $q->whereBetween('mo.date', [$startDate, $endDate]);
            })
            ->when($startDate && !$endDate, function ($q) use ($startDate) {
                $q->where('mo.date', '>=', $startDate);
            })
            ->when(!$startDate && $endDate, function ($q) use ($endDate) {
                $q->where('mo.date', '<=', $endDate);
            })
            ->select(
                'mo.id as mo_id',
                'mo.status as mo_status',
                'mo.process as mo_process',
                'sc.cust_id',
                'cust.cust_no',
                'cust.name as buyer_name',
                'sc.marketing_id',
                'mkt.full_name as marketing_full_name',
                'mkt.username as marketing_username',
                'mkt.status as marketing_status',
                'gg.id as greige_id',
                'gg.nama_kain as greige_name',
                \DB::raw('COALESCE(NULLIF(mcb.batch_qty, 0), wcb.batch_qty, 0) as total_batch'),
                \DB::raw('COALESCE(gg.qty_per_batch, 1) as per_batch'),
                \DB::raw('COALESCE(gg.nilai_penyusutan, 0) as susut'),
                'sg.price_param',
                'gg.unit as greige_unit'
            )
            ->get();

        $greigeMap = [];
        $buyerMap = [];
        $marketingMap = [];

        $summary = [
            'total_mo'           => 0,
            'total_batch'        => 0.0,
            'total_meter'        => 0.0,
            'total_yard'         => 0.0,
            'dyeing_mo'          => 0,
            'printing_mo'        => 0,
            'diposting_mo'       => 0,
            'disetujui_mo'       => 0,
            'ditolak_mo'         => 0,
            'closed_mo'          => 0,
            'total_greige_items' => 0,
            'total_buyers'       => 0,
            'total_marketings'   => 0,
        ];

        foreach ($rows as $row) {
            $totalBatch = (float) $row->total_batch;
            $perBatch   = (float) $row->per_batch;
            $susut      = (float) $row->susut;
            $priceParam = (int) ($row->price_param ?: ($row->greige_unit ?? 1));

            $qtyFinish = $totalBatch * $perBatch * (1 - ($susut / 100));
            if ($priceParam === 2) {
                $targetYard  = $qtyFinish;
                $targetMeter = $qtyFinish / 1.093613298;
            } else {
                $targetMeter = $qtyFinish;
                $targetYard  = $qtyFinish * 1.093613298;
            }

            $moProcess = (int) $row->mo_process;
            $moStatus  = (int) $row->mo_status;
            $isDyeing  = $moProcess === 1 ? 1 : 0;
            $isPrinting = $moProcess === 2 ? 1 : 0;

            $summary['total_mo']++;
            $summary['total_batch'] += $totalBatch;
            $summary['total_meter'] += $targetMeter;
            $summary['total_yard']  += $targetYard;
            $summary['dyeing_mo']   += $isDyeing;
            $summary['printing_mo'] += $isPrinting;
            if ($moStatus === 2) $summary['diposting_mo']++;
            elseif ($moStatus === 3) $summary['disetujui_mo']++;
            elseif ($moStatus === 4) $summary['ditolak_mo']++;
            elseif ($moStatus === 5) $summary['closed_mo']++;

            // 1. Aggregate Item Greige
            $greigeKey = $row->greige_id ? (string) $row->greige_id : 'unknown';
            if (!isset($greigeMap[$greigeKey])) {
                $greigeMap[$greigeKey] = [
                    'greige_id'   => $row->greige_id,
                    'nama_kain'   => $row->greige_name ?: 'Tanpa Nama Kain',
                    'total_mo'    => 0,
                    'total_batch' => 0.0,
                    'total_meter' => 0.0,
                    'total_yard'  => 0.0,
                    'dyeing_mo'   => 0,
                    'printing_mo' => 0,
                ];
            }
            $greigeMap[$greigeKey]['total_mo']++;
            $greigeMap[$greigeKey]['total_batch'] += $totalBatch;
            $greigeMap[$greigeKey]['total_meter'] += $targetMeter;
            $greigeMap[$greigeKey]['total_yard']  += $targetYard;
            $greigeMap[$greigeKey]['dyeing_mo']   += $isDyeing;
            $greigeMap[$greigeKey]['printing_mo'] += $isPrinting;

            // 2. Aggregate Buyer
            $buyerKey = $row->cust_id ? (string) $row->cust_id : 'unknown';
            if (!isset($buyerMap[$buyerKey])) {
                $buyerMap[$buyerKey] = [
                    'customer_id' => $row->cust_id,
                    'cust_no'     => $row->cust_no ?: '-',
                    'buyer_name'  => $row->buyer_name ?: 'Tanpa Nama Buyer',
                    'total_mo'    => 0,
                    'total_batch' => 0.0,
                    'total_meter' => 0.0,
                    'total_yard'  => 0.0,
                    'dyeing_mo'   => 0,
                    'printing_mo' => 0,
                ];
            }
            $buyerMap[$buyerKey]['total_mo']++;
            $buyerMap[$buyerKey]['total_batch'] += $totalBatch;
            $buyerMap[$buyerKey]['total_meter'] += $targetMeter;
            $buyerMap[$buyerKey]['total_yard']  += $targetYard;
            $buyerMap[$buyerKey]['dyeing_mo']   += $isDyeing;
            $buyerMap[$buyerKey]['printing_mo'] += $isPrinting;

            // 3. Aggregate Nama Marketing (hanya marketing yang aktif: user.status = 10)
            if ((int) $row->marketing_status === 10) {
                $mktKey = $row->marketing_id ? (string) $row->marketing_id : 'unknown';
                $mktName = $row->marketing_full_name ?: ($row->marketing_username ?: 'Tanpa Marketing');
                if (!isset($marketingMap[$mktKey])) {
                    $marketingMap[$mktKey] = [
                        'marketing_id'   => $row->marketing_id,
                        'marketing_name' => $mktName,
                        'username'       => $row->marketing_username ?: '-',
                        'total_mo'       => 0,
                        'total_batch'    => 0.0,
                        'total_meter'    => 0.0,
                        'total_yard'     => 0.0,
                        'dyeing_mo'      => 0,
                        'printing_mo'    => 0,
                        'diposting_mo'   => 0,
                        'disetujui_mo'   => 0,
                        'closed_mo'      => 0,
                    ];
                }
                $marketingMap[$mktKey]['total_mo']++;
                $marketingMap[$mktKey]['total_batch'] += $totalBatch;
                $marketingMap[$mktKey]['total_meter'] += $targetMeter;
                $marketingMap[$mktKey]['total_yard']  += $targetYard;
                $marketingMap[$mktKey]['dyeing_mo']   += $isDyeing;
                $marketingMap[$mktKey]['printing_mo'] += $isPrinting;
                if ($moStatus === 2) $marketingMap[$mktKey]['diposting_mo']++;
                elseif ($moStatus === 3) $marketingMap[$mktKey]['disetujui_mo']++;
                elseif ($moStatus === 5) $marketingMap[$mktKey]['closed_mo']++;
            }
        }

        $totalYardAll = $summary['total_yard'];
        $finalizeList = function (array $map, ?int $limit = null) use ($totalYardAll) {
            $list = array_values($map);
            usort($list, function ($a, $b) {
                if ($b['total_yard'] == $a['total_yard']) {
                    return $b['total_mo'] <=> $a['total_mo'];
                }
                return $b['total_yard'] <=> $a['total_yard'];
            });
            if ($limit !== null) {
                $list = array_slice($list, 0, $limit);
            }
            foreach ($list as $idx => &$item) {
                $item['rank']        = $idx + 1;
                $item['total_batch'] = round($item['total_batch'], 2);
                $item['total_meter'] = round($item['total_meter'], 2);
                $item['total_yard']  = round($item['total_yard'], 2);
                $item['share_pct']   = $totalYardAll > 0
                    ? round(($item['total_yard'] / $totalYardAll) * 100, 2)
                    : 0;
            }
            return $list;
        };

        $summary['total_batch']        = round($summary['total_batch'], 2);
        $summary['total_meter']        = round($summary['total_meter'], 2);
        $summary['total_yard']         = round($summary['total_yard'], 2);
        $summary['total_greige_items'] = count($greigeMap);
        $summary['total_buyers']       = count($buyerMap);
        $summary['total_marketings']   = count($marketingMap);

        return response()->json([
            'status' => 'success',
            'data'   => [
                'summary'      => $summary,
                'top_greige'   => $finalizeList($greigeMap, 10),
                'top_buyer'    => $finalizeList($buyerMap, 10),
                'by_marketing' => $finalizeList($marketingMap, null),
            ],
        ]);
    }
}
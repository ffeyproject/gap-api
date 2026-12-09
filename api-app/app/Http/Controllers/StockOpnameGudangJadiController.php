<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class StockOpnameGudangJadiController extends Controller
{
    private const GRADE_LABELS = [
        1 => 'A',
        2 => 'B',
        3 => 'C',
        4 => 'PK',
        5 => 'Sample',
        6 => 'A+',
        7 => 'A*',
    ];

    private const OPNAME_STATUS_LABELS = [
        1 => 'Stock',
        2 => 'Verified',
        3 => 'Out',
    ];

    private const OPNAME_STATUS_BADGES = [
        1 => 'warning',
        2 => 'success',
        3 => 'danger',
    ];

    private const GUDANG_STATUS_LABELS = [
        1 => 'Stock',
        2 => 'Out',
        3 => 'Siap Kirim',
        4 => 'Proses Surat Jalan',
        5 => 'Mutasi Ex Finish',
        6 => 'Pindah Gudang',
        7 => 'Mutasi Ke Processing',
    ];

    private const GUDANG_STATUS_BADGES = [
        1 => 'success',
        2 => 'danger',
        3 => 'primary',
        4 => 'info',
        5 => 'warning',
        6 => 'warning',
        7 => 'warning',
    ];

    /**
     * Ambil daftar kode lokasi / rak yang tersedia di trn_gudang_jadi_opname_pcs
     */
    public function locations()
    {
        $locs = DB::table('trn_gudang_jadi_opname_pcs')
            ->whereNotNull('locs_code')
            ->where('locs_code', '!=', '')
            ->distinct()
            ->orderBy('locs_code', 'asc')
            ->pluck('locs_code');

        return response()->json([
            'status' => 'success',
            'data'   => $locs,
        ]);
    }

    /**
     * Rekap Stok Opname Gudang Jadi (dikelompokkan per Lokasi, Motif, Warna, Grade, Status, Satuan)
     */
    public function rekap(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'start_date'   => 'nullable|date',
            'end_date'     => 'nullable|date',
            'locs_code'    => 'nullable|string',
            'grade'        => 'nullable|numeric',
            'status'       => 'nullable|numeric',
            'jenis_proses' => 'nullable|numeric|in:1,2',
            'search'       => 'nullable|string',
            'page'         => 'nullable|integer|min:1',
            'per_page'     => 'nullable|integer|min:1|max:5000',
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
        $locsCode    = trim($request->input('locs_code', ''));
        $grade       = $request->input('grade');
        $status      = $request->input('status');
        $jenisProses = $request->input('jenis_proses');
        $search      = trim($request->input('search', ''));
        $perPage     = (int) $request->input('per_page', 100);

        $unitCaseSql = "CASE WHEN t.unit = '1' OR UPPER(t.unit) LIKE '%YARD%' THEN 'Yard' WHEN t.unit = '2' OR UPPER(t.unit) LIKE '%METER%' THEN 'Meter' WHEN t.unit = '3' OR UPPER(t.unit) LIKE '%PCS%' THEN 'Pcs' WHEN t.unit = '4' OR UPPER(t.unit) LIKE '%KG%' OR UPPER(t.unit) LIKE '%KILOGRAM%' THEN 'Kilogram' ELSE COALESCE(t.unit, '-') END";
        $motifSql    = "COALESCE(NULLIF(TRIM(g_group.nama_kain), ''), NULLIF(TRIM(g_mst.nama_kain), ''), NULLIF(TRIM(t.qr_code_desc), ''), '-')";
        $articleSql  = "COALESCE(NULLIF(TRIM(mo.article), ''), NULLIF(TRIM(sc_g.artikel_sc), ''), '-')";
        $colorSql    = "COALESCE(NULLIF(TRIM(gj.color), ''), '-')";
        $locsSql     = "COALESCE(NULLIF(TRIM(t.locs_code), ''), 'TRANSIT')";

        $baseQuery = $this->buildBaseQuery($startDate, $endDate, $locsCode, $grade, $status, $jenisProses, $search, $request->all());

        // Summary KPI dari data yang terfilter
        $summary = $this->calculateSummary(clone $baseQuery);

        // Grouped Rekap
        $paginator = (clone $baseQuery)
            ->select([
                DB::raw("{$locsSql} as locs_code"),
                DB::raw("{$motifSql} as motif"),
                DB::raw("{$articleSql} as article"),
                DB::raw("{$colorSql} as color"),
                't.grade',
                't.status',
                DB::raw("{$unitCaseSql} as unit_label"),
                DB::raw("COUNT(t.id) as total_pcs"),
                DB::raw("SUM(t.qty) as total_qty"),
                DB::raw("MAX(t.created_at) as last_opname_at"),
            ])
            ->groupBy([
                DB::raw($locsSql),
                DB::raw($motifSql),
                DB::raw($articleSql),
                DB::raw($colorSql),
                't.grade',
                't.status',
                DB::raw($unitCaseSql),
            ])
            ->orderByDesc('last_opname_at')
            ->orderBy('locs_code', 'asc')
            ->orderBy('motif', 'asc')
            ->paginate($perPage);

        $rows = collect($paginator->items())->map(function ($row) {
            $g = (int) $row->grade;
            $s = (int) $row->status;
            return [
                'locs_code'      => $row->locs_code,
                'motif'          => $row->motif,
                'article'        => $row->article,
                'color'          => $row->color,
                'grade'          => $g,
                'grade_label'    => self::GRADE_LABELS[$g] ?? ('Grade ' . $g),
                'status'         => $s,
                'status_label'   => self::OPNAME_STATUS_LABELS[$s] ?? 'Unknown',
                'status_badge'   => self::OPNAME_STATUS_BADGES[$s] ?? 'secondary',
                'unit_label'     => $row->unit_label,
                'total_pcs'      => (int) $row->total_pcs,
                'total_qty'      => round((float) $row->total_qty, 2),
                'last_opname_at' => $row->last_opname_at ? date('Y-m-d H:i', (int) $row->last_opname_at) : '-',
            ];
        });

        return response()->json([
            'status' => 'success',
            'data'   => [
                'rekap'      => $rows,
                'summary'    => $summary,
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page'    => $paginator->lastPage(),
                    'per_page'     => $paginator->perPage(),
                    'total'        => $paginator->total(),
                ],
            ],
        ]);
    }

    /**
     * Data Pcs (Detail per Roll) dengan pagination
     */
    public function index(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'start_date'   => 'nullable|date',
            'end_date'     => 'nullable|date',
            'locs_code'    => 'nullable|string',
            'opname_code'  => 'nullable|string',
            'motif'        => 'nullable|string',
            'color'        => 'nullable|string',
            'grade'        => 'nullable|numeric',
            'status'       => 'nullable|numeric',
            'jenis_proses' => 'nullable|numeric|in:1,2',
            'search'       => 'nullable|string',
            'page'         => 'nullable|integer|min:1',
            'per_page'     => 'nullable|integer|min:1|max:5000',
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
        $locsCode    = trim($request->input('locs_code', ''));
        $opnameCode  = trim($request->input('opname_code', ''));
        $motif       = trim($request->input('motif', ''));
        $color       = trim($request->input('color', ''));
        $grade       = $request->input('grade');
        $status      = $request->input('status');
        $jenisProses = $request->input('jenis_proses');
        $search      = trim($request->input('search', ''));
        $perPage     = (int) $request->input('per_page', 100);

        $unitCaseSql = "CASE WHEN t.unit = '1' OR UPPER(t.unit) LIKE '%YARD%' THEN 'Yard' WHEN t.unit = '2' OR UPPER(t.unit) LIKE '%METER%' THEN 'Meter' WHEN t.unit = '3' OR UPPER(t.unit) LIKE '%PCS%' THEN 'Pcs' WHEN t.unit = '4' OR UPPER(t.unit) LIKE '%KG%' OR UPPER(t.unit) LIKE '%KILOGRAM%' THEN 'Kilogram' ELSE COALESCE(t.unit, '-') END";
        $motifSql    = "COALESCE(NULLIF(TRIM(g_group.nama_kain), ''), NULLIF(TRIM(g_mst.nama_kain), ''), NULLIF(TRIM(t.qr_code_desc), ''), '-')";
        $articleSql  = "COALESCE(NULLIF(TRIM(mo.article), ''), NULLIF(TRIM(sc_g.artikel_sc), ''), '-')";
        $colorSql    = "COALESCE(NULLIF(TRIM(gj.color), ''), '-')";

        $baseQuery = $this->buildBaseQuery($startDate, $endDate, $locsCode, $grade, $status, $jenisProses, $search, $request->all());

        if ($opnameCode !== '') {
            $baseQuery->whereRaw("TRIM(COALESCE(t.opname_code, '')) = ?", [$opnameCode]);
        }
        if ($motif !== '') {
            $baseQuery->whereRaw("{$motifSql} = ?", [$motif]);
        }
        if ($color !== '') {
            $baseQuery->whereRaw("{$colorSql} = ?", [$color]);
        }

        $summary = $this->calculateSummary(clone $baseQuery);

        $paginator = (clone $baseQuery)
            ->select([
                't.id',
                't.id_trn_gudang_jadi',
                't.opname_code',
                't.qr_code',
                't.qr_code_desc',
                't.qty',
                't.unit',
                't.grade',
                't.join_piece',
                DB::raw("COALESCE(NULLIF(t.locs_code, ''), 'TRANSIT') as locs_code"),
                't.status',
                't.remark',
                't.created_at',
                't.updated_at',
                'gj.status as stock_status',
                'gj.color as gj_color',
                'gj.no as gj_no',
                'gj.date as gj_date',
                'wo.no as wo_no',
                'sc.no as sc_no',
                DB::raw("COALESCE(NULLIF(TRIM(mo.design), ''), '') as design"),
                DB::raw("COALESCE(NULLIF(TRIM(mo.no_po), ''), NULLIF(TRIM(sc.no_po), ''), '-') as no_po"),
                DB::raw("COALESCE(mkt.full_name, mkt.username, '-') as marketing_name"),
                DB::raw("COALESCE(cust.name, '-') as customer_name"),
                DB::raw("{$motifSql} as motif"),
                DB::raw("{$articleSql} as article"),
                DB::raw("{$unitCaseSql} as unit_label"),
                'sc_g.process as jenis_proses',
            ])
            ->orderByDesc('t.id')
            ->paginate($perPage);

        $rawItems = collect($paginator->items());
        $defectsByQr = $this->getDefectsByQrCodes($rawItems->pluck('qr_code')->filter()->all());

        $items = $rawItems->map(function ($r) use ($defectsByQr) {
            $g = (int) $r->grade;
            $s = (int) $r->status;
            $gs = $r->stock_status !== null ? (int) $r->stock_status : null;
            $jp = $r->jenis_proses !== null ? (int) $r->jenis_proses : null;

            $cleanQr = $this->extractCleanQr($r->qr_code);
            $defectInfo = $defectsByQr[$cleanQr] ?? [
                'defect_codes'       => '',
                'defect_summary'     => '',
                'defect_count'       => 0,
                'defect_total_point' => 0,
                'defects'            => [],
                'defect_items'       => [],
            ];

            return [
                'id'                 => $r->id,
                'id_trn_gudang_jadi' => $r->id_trn_gudang_jadi,
                'opname_code'        => $r->opname_code ?: '-',
                'qr_code'            => $r->qr_code ?: '-',
                'qr_code_desc'       => $r->qr_code_desc ?: '-',
                'qty'                => round((float) $r->qty, 2),
                'unit_label'         => $r->unit_label,
                'grade'              => $g,
                'grade_label'        => self::GRADE_LABELS[$g] ?? ('Grade ' . $g),
                'join_piece'         => $r->join_piece ?: '-',
                'locs_code'          => $r->locs_code,
                'status'             => $s,
                'status_label'       => self::OPNAME_STATUS_LABELS[$s] ?? 'Unknown',
                'status_badge'       => self::OPNAME_STATUS_BADGES[$s] ?? 'secondary',
                'stock_status'       => $gs,
                'stock_status_label' => $gs !== null ? (self::GUDANG_STATUS_LABELS[$gs] ?? 'Unknown') : '-',
                'stock_status_badge' => $gs !== null ? (self::GUDANG_STATUS_BADGES[$gs] ?? 'secondary') : 'light',
                'wo_no'              => $r->wo_no ?: '-',
                'sc_no'              => $r->sc_no ?: '-',
                'design'             => $r->design ?: '',
                'no_po'              => $r->no_po ?: '-',
                'marketing_name'     => $r->marketing_name ?: '-',
                'customer_name'      => $r->customer_name ?: '-',
                'motif'              => $r->motif ?: '-',
                'article'            => $r->article ?: '-',
                'color'              => $r->gj_color ?: '-',
                'jenis_proses'       => $jp,
                'jenis_proses_label' => $jp === 1 ? 'Dyeing' : ($jp === 2 ? 'Printing' : '-'),
                'remark'             => $r->remark ?: '',
                'created_at'         => $r->created_at ? date('Y-m-d H:i', (int) $r->created_at) : '-',
                'created_date'       => $r->created_at ? date('Y-m-d', (int) $r->created_at) : null,
                'defect_codes'       => $defectInfo['defect_codes'],
                'defect_summary'     => $defectInfo['defect_summary'],
                'defect_count'       => $defectInfo['defect_count'],
                'defect_total_point' => $defectInfo['defect_total_point'],
                'defects'            => $defectInfo['defects'],
                'defect_items'       => $defectInfo['defect_items'],
            ];
        });

        return response()->json([
            'status' => 'success',
            'data'   => [
                'items'      => $items,
                'summary'    => $summary,
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page'    => $paginator->lastPage(),
                    'per_page'     => $paginator->perPage(),
                    'total'        => $paginator->total(),
                ],
            ],
        ]);
    }

    private function buildBaseQuery($startDate, $endDate, $locsCode, $grade, $status, $jenisProses, $search, array $colFilters = [])
    {
        $query = DB::table('trn_gudang_jadi_opname_pcs as t')
            ->leftJoin('trn_gudang_jadi as gj', 't.id_trn_gudang_jadi', '=', 'gj.id')
            ->leftJoin('trn_wo as wo', 'gj.wo_id', '=', 'wo.id')
            ->leftJoin('mst_greige as g_mst', 'wo.greige_id', '=', 'g_mst.id')
            ->leftJoin('trn_mo as mo', 'wo.mo_id', '=', 'mo.id')
            ->leftJoin('trn_sc_greige as sc_g', 'mo.sc_greige_id', '=', 'sc_g.id')
            ->leftJoin('mst_greige_group as g_group', 'sc_g.greige_group_id', '=', 'g_group.id')
            ->leftJoin('trn_sc as sc', 'sc_g.sc_id', '=', 'sc.id')
            ->leftJoin('user as mkt', 'sc.marketing_id', '=', 'mkt.id')
            ->leftJoin('mst_customer as cust', 'sc.cust_id', '=', 'cust.id');

        if (!empty($startDate) && !empty($endDate)) {
            $fromTs = strtotime($startDate . ' 00:00:00');
            $toTs   = strtotime($endDate . ' 23:59:59');
            if ($fromTs && $toTs) {
                $query->whereBetween('t.created_at', [$fromTs, $toTs]);
            }
        } elseif (!empty($startDate)) {
            $fromTs = strtotime($startDate . ' 00:00:00');
            if ($fromTs) {
                $query->where('t.created_at', '>=', $fromTs);
            }
        } elseif (!empty($endDate)) {
            $toTs = strtotime($endDate . ' 23:59:59');
            if ($toTs) {
                $query->where('t.created_at', '<=', $toTs);
            }
        }

        if ($locsCode !== '') {
            if (strtoupper($locsCode) === 'TRANSIT') {
                $query->where(function ($q) {
                    $q->whereNull('t.locs_code')->orWhereRaw("TRIM(t.locs_code) = ''")->orWhereRaw("TRIM(t.locs_code) = 'TRANSIT'");
                });
            } else {
                $query->whereRaw("TRIM(COALESCE(t.locs_code, '')) = ?", [$locsCode]);
            }
        }

        if ($grade !== null && $grade !== '') {
            $query->where('t.grade', (int) $grade);
        }

        if ($status !== null && $status !== '') {
            $query->where('t.status', (int) $status);
        }

        if ($jenisProses !== null && $jenisProses !== '') {
            $query->where('sc_g.process', (int) $jenisProses);
        }

        if ($search !== '') {
            $kw = '%' . strtolower($search) . '%';
            $query->where(function ($sub) use ($kw) {
                $sub->whereRaw('LOWER(COALESCE(t.opname_code, \'\')) LIKE ?', [$kw])
                    ->orWhereRaw('LOWER(COALESCE(t.qr_code, \'\')) LIKE ?', [$kw])
                    ->orWhereRaw('LOWER(COALESCE(t.locs_code, \'\')) LIKE ?', [$kw])
                    ->orWhereRaw('LOWER(COALESCE(t.qr_code_desc, \'\')) LIKE ?', [$kw])
                    ->orWhereRaw('LOWER(COALESCE(gj.color, \'\')) LIKE ?', [$kw])
                    ->orWhereRaw('LOWER(COALESCE(wo.no, \'\')) LIKE ?', [$kw])
                    ->orWhereRaw('LOWER(COALESCE(sc.no, \'\')) LIKE ?', [$kw])
                    ->orWhereRaw('LOWER(COALESCE(cust.name, \'\')) LIKE ?', [$kw])
                    ->orWhereRaw('LOWER(COALESCE(mkt.full_name, \'\')) LIKE ?', [$kw])
                    ->orWhereRaw('LOWER(COALESCE(g_group.nama_kain, \'\')) LIKE ?', [$kw])
                    ->orWhereRaw('LOWER(COALESCE(g_mst.nama_kain, \'\')) LIKE ?', [$kw])
                    ->orWhereRaw('LOWER(COALESCE(mo.article, \'\')) LIKE ?', [$kw])
                    ->orWhereRaw('LOWER(COALESCE(sc_g.artikel_sc, \'\')) LIKE ?', [$kw]);
            });
        }

        // Per-column table filters
        $colLocs = trim((string) ($colFilters['col_locs'] ?? ''));
        if ($colLocs !== '') {
            $query->whereRaw("LOWER(COALESCE(NULLIF(t.locs_code, ''), 'TRANSIT')) LIKE ?", ['%' . strtolower($colLocs) . '%']);
        }

        $colMotif = trim((string) ($colFilters['col_motif'] ?? ''));
        if ($colMotif !== '') {
            $query->whereRaw("LOWER(COALESCE(g_group.nama_kain, g_mst.nama_kain, t.qr_code_desc, '-')) LIKE ?", ['%' . strtolower($colMotif) . '%']);
        }

        $colArticle = trim((string) ($colFilters['col_article'] ?? ''));
        if ($colArticle !== '') {
            $query->whereRaw("LOWER(COALESCE(NULLIF(TRIM(mo.article), ''), NULLIF(TRIM(sc_g.artikel_sc), ''), '-')) LIKE ?", ['%' . strtolower($colArticle) . '%']);
        }

        $colColor = trim((string) ($colFilters['col_color'] ?? ''));
        if ($colColor !== '') {
            $query->whereRaw("LOWER(COALESCE(gj.color, '-')) LIKE ?", ['%' . strtolower($colColor) . '%']);
        }

        $colUnit = trim((string) ($colFilters['col_unit'] ?? ''));
        if ($colUnit !== '') {
            $unitCaseSql = "CASE WHEN t.unit = '1' OR UPPER(t.unit) LIKE '%YARD%' THEN 'Yard' WHEN t.unit = '2' OR UPPER(t.unit) LIKE '%METER%' THEN 'Meter' WHEN t.unit = '3' OR UPPER(t.unit) LIKE '%PCS%' THEN 'Pcs' WHEN t.unit = '4' OR UPPER(t.unit) LIKE '%KG%' OR UPPER(t.unit) LIKE '%KILOGRAM%' THEN 'Kilogram' ELSE COALESCE(t.unit, '-') END";
            $query->whereRaw("LOWER({$unitCaseSql}) LIKE ?", ['%' . strtolower($colUnit) . '%']);
        }

        $colGrade = $colFilters['col_grade'] ?? null;
        if ($colGrade !== null && $colGrade !== '') {
            $query->where('t.grade', (int) $colGrade);
        }

        $colStatus = $colFilters['col_status'] ?? null;
        if ($colStatus !== null && $colStatus !== '') {
            $query->where('t.status', (int) $colStatus);
        }

        $colOpnameCode = trim((string) ($colFilters['col_opname_code'] ?? ''));
        if ($colOpnameCode !== '') {
            $query->whereRaw("LOWER(COALESCE(t.opname_code, '')) LIKE ?", ['%' . strtolower($colOpnameCode) . '%']);
        }

        $colQrCode = trim((string) ($colFilters['col_qr_code'] ?? ''));
        if ($colQrCode !== '') {
            $query->whereRaw("LOWER(COALESCE(t.qr_code, '')) LIKE ?", ['%' . strtolower($colQrCode) . '%']);
        }

        $colWoNo = trim((string) ($colFilters['col_wo_no'] ?? ''));
        if ($colWoNo !== '') {
            $query->whereRaw("LOWER(COALESCE(wo.no, '')) LIKE ?", ['%' . strtolower($colWoNo) . '%']);
        }

        $colScNo = trim((string) ($colFilters['col_sc_no'] ?? ''));
        if ($colScNo !== '') {
            $query->whereRaw("LOWER(COALESCE(sc.no, '')) LIKE ?", ['%' . strtolower($colScNo) . '%']);
        }

        $colBuyer = trim((string) ($colFilters['col_buyer'] ?? ''));
        if ($colBuyer !== '') {
            $query->whereRaw("LOWER(COALESCE(cust.name, '')) LIKE ?", ['%' . strtolower($colBuyer) . '%']);
        }

        $colMarketing = trim((string) ($colFilters['col_marketing'] ?? ''));
        if ($colMarketing !== '') {
            $query->whereRaw("LOWER(COALESCE(mkt.full_name, mkt.username, '')) LIKE ?", ['%' . strtolower($colMarketing) . '%']);
        }

        $colProcess = $colFilters['col_process'] ?? null;
        if ($colProcess !== null && $colProcess !== '') {
            $query->where('sc_g.process', (int) $colProcess);
        }

        return $query;
    }

    private function calculateSummary($query)
    {
        $agg = $query->select([
            DB::raw('COUNT(t.id) as total_pcs'),
            DB::raw('COALESCE(SUM(t.qty), 0) as total_qty'),
            DB::raw("COUNT(DISTINCT NULLIF(t.locs_code, '')) as total_rak"),
            DB::raw('SUM(CASE WHEN t.status = 1 THEN 1 ELSE 0 END) as total_stock'),
            DB::raw('COALESCE(SUM(CASE WHEN t.status = 1 THEN t.qty ELSE 0 END), 0) as total_qty_stock'),
            DB::raw('SUM(CASE WHEN t.status = 2 THEN 1 ELSE 0 END) as total_verified'),
            DB::raw('COALESCE(SUM(CASE WHEN t.status = 2 THEN t.qty ELSE 0 END), 0) as total_qty_verified'),
            DB::raw('SUM(CASE WHEN t.status = 3 THEN 1 ELSE 0 END) as total_out'),
            DB::raw('COALESCE(SUM(CASE WHEN t.status = 3 THEN t.qty ELSE 0 END), 0) as total_qty_out'),
        ])->first();

        return [
            'total_pcs'          => (int) ($agg->total_pcs ?? 0),
            'total_qty'          => round((float) ($agg->total_qty ?? 0), 2),
            'total_rak'          => (int) ($agg->total_rak ?? 0),
            'total_stock'        => (int) ($agg->total_stock ?? 0),
            'total_qty_stock'    => round((float) ($agg->total_qty_stock ?? 0), 2),
            'total_verified'     => (int) ($agg->total_verified ?? 0),
            'total_qty_verified' => round((float) ($agg->total_qty_verified ?? 0), 2),
            'total_out'          => (int) ($agg->total_out ?? 0),
            'total_qty_out'      => round((float) ($agg->total_qty_out ?? 0), 2),
        ];
    }

    private function extractCleanQr($qrCode)
    {
        $qr = trim((string) $qrCode);
        if (preg_match('/^\[([^\]]+)\]/', $qr, $m)) {
            return trim($m[1]);
        }
        return $qr;
    }

    private function getDefectsByQrCodes(array $rawQrCodes)
    {
        $cleanQrs = collect($rawQrCodes)
            ->map(function ($qr) {
                return $this->extractCleanQr($qr);
            })
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($cleanQrs)) {
            return [];
        }

        $insDefects = DB::table('inspecting_item as ii')
            ->join('defect_inspecting_items as d', 'd.inspecting_item_id', '=', 'ii.id')
            ->leftJoin('mst_kode_defect as k', 'k.id', '=', 'd.mst_kode_defect_id')
            ->whereIn('ii.qr_code', $cleanQrs)
            ->select([
                'ii.qr_code',
                'k.kode',
                'k.nama_defect',
                'k.asal_defect',
                'd.meterage',
                'd.point',
            ])
            ->get();

        $mklDefects = DB::table('inspecting_mkl_bj_items as mi')
            ->join('defect_inspecting_items as d', 'd.inspecting_mklbj_item_id', '=', 'mi.id')
            ->leftJoin('mst_kode_defect as k', 'k.id', '=', 'd.mst_kode_defect_id')
            ->whereIn('mi.qr_code', $cleanQrs)
            ->select([
                'mi.qr_code',
                'k.kode',
                'k.nama_defect',
                'k.asal_defect',
                'd.meterage',
                'd.point',
            ])
            ->get();

        $allDefects = $insDefects->concat($mklDefects)->groupBy('qr_code');

        $result = [];
        foreach ($allDefects as $qr => $rows) {
            $groupedByKode = [];
            $defectItems = [];
            $totalPoint = 0;

            foreach ($rows as $row) {
                $kode = $row->kode ?: '-';
                $nama = $row->nama_defect ?: '-';
                $asal = $row->asal_defect ?: '-';
                $meterage = $row->meterage !== null && $row->meterage !== '' ? (string) $row->meterage : '-';
                $point = is_numeric($row->point) ? (float) $row->point : 0;
                $totalPoint += $point;

                $defectItems[] = [
                    'kode'        => $kode,
                    'nama_defect' => $nama,
                    'asal_defect' => $asal,
                    'meterage'    => $meterage,
                    'point'       => $point,
                ];

                if (!isset($groupedByKode[$kode])) {
                    $groupedByKode[$kode] = [
                        'kode'        => $kode,
                        'nama_defect' => $nama,
                        'asal_defect' => $asal,
                        'count'       => 0,
                        'meterages'   => [],
                        'total_point' => 0,
                    ];
                }

                $groupedByKode[$kode]['count']++;
                $groupedByKode[$kode]['total_point'] += $point;
                if ($meterage !== '-') {
                    $groupedByKode[$kode]['meterages'][] = $meterage;
                }
            }

            $defectsList = array_values($groupedByKode);
            $codesStr = implode(', ', array_map(function ($d) {
                return $d['kode'];
            }, $defectsList));
            $summaryStr = implode(', ', array_map(function ($d) {
                return "{$d['kode']} ({$d['nama_defect']})";
            }, $defectsList));

            $result[$qr] = [
                'defect_codes'       => $codesStr,
                'defect_summary'     => $summaryStr,
                'defect_count'       => count($defectItems),
                'defect_total_point' => round($totalPoint, 2),
                'defects'            => $defectsList,
                'defect_items'       => $defectItems,
            ];
        }

        return $result;
    }
}

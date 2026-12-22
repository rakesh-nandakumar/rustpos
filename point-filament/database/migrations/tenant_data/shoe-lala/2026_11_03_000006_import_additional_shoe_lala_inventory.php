<?php

use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\SubCategory;
use App\Models\Central\Tenant;
use App\Models\Inventory\Grn;
use App\Models\Lookups\GrnStatus;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\User;
use App\Services\CurrentContext;
use App\Services\GrnService;
use App\Support\SortCodeGenerator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Five supplied inventory lists, received into SHOE LALA's opening stock. */
return new class extends Migration
{
    private const TENANT_ID = 10;

    private const CHUNK_SIZE = 75;

    /** Source name, main category, subcategory, rows, units, GRN reference prefix. */
    private const SOURCES = [
        ['ladies_heels_inventory_2.json', 'LADIES', 'HEELS', 72, 73, 'LH2-T10-OPENING'],
        ['courtbox_inventory.json', 'LADIES', 'Court Shoes', 12, 12, 'CBOX-T10-OPENING'],
        ['decksind_kids_decks_inventory.json', 'KIDS', 'DECKS', 54, 58, 'DIND-T10-OPENING'],
        ['courtind_ladies_court_shoes_inventory.json', 'LADIES', 'Court Shoes', 85, 89, 'CIND-T10-OPENING'],
        ['ladies_heels_inventory.json', 'LADIES', 'HEELS', 22, 25, 'LH1-T10-OPENING'],
    ];

    /** Reviewed source rows: name, barcode, quantity, purchase price, selling price. */
    private const ITEMS = [
        'ladies_heels_inventory_2.json' => [
            ['NCA1 - NCA1001 - 37 - LCKT', 'NCA100137', 1, 2450, 4290],
            ['NCA1 - NCA1001 - 38 - LCKT', 'NCA100138', 1, 2450, 4290],
            ['NCA1 - NCA1001 - 41 - LCKT', 'NCA100141', 1, 2450, 4290],
            ['NCA1 - NCA1002 - 37 - LCKT', 'NCA100237', 1, 2450, 4290],
            ['NCA1 - NCA1002 - 38 - LCKT', 'NCA100238', 1, 2450, 4290],
            ['NCA1 - NCA1002 - 39 - LCKT', 'NCA100239', 1, 2450, 4290],
            ['NCA1 - NCA1002 - 40 - LCKT', 'NCA100240', 1, 2450, 4290],
            ['NCA1 - NCA1002 - 41 - LCKT', 'NCA100241', 1, 2450, 4290],
            ['NCA1 - NCA1003 - 37 - LCKT', 'NCA100337', 1, 2450, 4290],
            ['NCA1 - NCA1003 - 38 - LCKT', 'NCA100338', 1, 2450, 4290],
            ['NCA1 - NCA1003 - 39 - LCKT', 'NCA100339', 1, 2450, 4290],
            ['NCA1 - NCA1003 - 40 - LCKT', 'NCA100340', 1, 2450, 4290],
            ['NCA1 - NCA1003 - 41 - LCKT', 'NCA100341', 1, 2450, 4290],
            ['NCA1 - NCA1004 - 37 - LCKT', 'NCA100437', 1, 2450, 4290],
            ['NCA1 - NCA1004 - 38 - LCKT', 'NCA100438', 1, 2450, 4290],
            ['NCA1 - NCA1004 - 39 - LCKT', 'NCA100439', 1, 2450, 4290],
            ['NCA1 - NCA1004 - 40 - LCKT', 'NCA100440', 1, 2450, 4290],
            ['NCA1 - NCA1004 - 41 - LCKT', 'NCA100441', 1, 2450, 4290],
            ['NCA1 - NCA1005 - 37 - LCKT', 'NCA100537', 1, 2450, 4290],
            ['NCA1 - NCA1005 - 38 - LCKT', 'NCA100538', 1, 2450, 4290],
            ['NCA1 - NCA1005 - 40 - LCKT', 'NCA100540', 1, 2450, 4290],
            ['NCA1 - NCA1005 - 41 - LCKT', 'NCA100541', 1, 2450, 4290],
            ['NCA1 - NCA1006 - 37 - BGTT', 'NCA100637', 1, 1800, 4290],
            ['NCA1 - NCA1006 - 38 - BGTT', 'NCA100638', 1, 1800, 4290],
            ['NCA1 - NCA1006 - 39 - BGTT', 'NCA100639', 1, 1800, 4290],
            ['NCA1 - NCA1006 - 40 - BGTT', 'NCA100640', 1, 1800, 4290],
            ['NCA1 - NCA1006 - 41 - BGTT', 'NCA100641', 1, 1800, 4290],
            ['NCA1 - NCA1007 - 37 - LCKT', 'NCA100737', 1, 2450, 4290],
            ['NCA1 - NCA1007 - 38 - LCKT', 'NCA100738', 1, 2450, 4290],
            ['NCA1 - NCA1007 - 39 - LCKT', 'NCA100739', 1, 2450, 4290],
            ['NCA1 - NCA1007 - 40 - LCKT', 'NCA100740', 1, 2450, 4290],
            ['NCA1 - NCA1007 - 41 - LCKT', 'NCA100741', 1, 2450, 4290],
            ['NCA1 - NCA1008 - 37 - LCKT', 'NCA100837', 1, 2450, 4290],
            ['NCA1 - NCA1008 - 38 - LCKT', 'NCA100838', 1, 2450, 4290],
            ['NCA1 - NCA1008 - 39 - LCKT', 'NCA100839', 2, 2450, 4290],
            ['NCA1 - NCA1008 - 40 - LCKT', 'NCA100840', 1, 2450, 4290],
            ['NCA1 - NCA1008 - 41 - LCKT', 'NCA100841', 1, 2450, 4290],
            ['NCA1 - NCA1009 - 37 - LCKT', 'NCA100937', 1, 2450, 4290],
            ['NCA1 - NCA1009 - 38 - LCKT', 'NCA100938', 1, 2450, 4290],
            ['NCA1 - NCA1009 - 39 - LCKT', 'NCA100939', 1, 2450, 4290],
            ['NCA1 - NCA1009 - 40 - LCKT', 'NCA100940', 1, 2450, 4290],
            ['NCA1 - NCA1009 - 41 - LCKT', 'NCA100941', 1, 2450, 4290],
            ['NCA1 - NCA1010 - 37 - LCKT', 'NCA101037', 1, 2450, 4290],
            ['NCA1 - NCA1010 - 38 - LCKT', 'NCA101038', 1, 2450, 4290],
            ['NCA1 - NCA1010 - 39 - LCKT', 'NCA101039', 1, 2450, 4290],
            ['NCA1 - NCA1010 - 40 - LCKT', 'NCA101040', 1, 2450, 4290],
            ['NCA1 - NCA1010 - 41 - LCKT', 'NCA101041', 1, 2450, 4290],
            ['NCA1 - NCA1011 - 37 - LCKT', 'NCA101137', 1, 2450, 4290],
            ['NCA1 - NCA1011 - 38 - LCKT', 'NCA101138', 1, 2450, 4290],
            ['NCA1 - NCA1011 - 39 - LCKT', 'NCA101139', 1, 2450, 4290],
            ['NCA1 - NCA1011 - 40 - LCKT', 'NCA101140', 1, 2450, 4290],
            ['NCA1 - NCA1011 - 41 - LCKT', 'NCA101141', 1, 2450, 4290],
            ['NCA1 - NCA1012 - 37 - BGTT', 'NCA101237', 1, 1800, 2490],
            ['NCA1 - NCA1012 - 38 - BGTT', 'NCA101238', 1, 1800, 2490],
            ['NCA1 - NCA1012 - 39 - BGTT', 'NCA101239', 1, 1800, 2490],
            ['NCA1 - NCA1012 - 40 - BGTT', 'NCA101240', 1, 1800, 2490],
            ['NCA1 - NCA1012 - 41 - BGTT', 'NCA101241', 1, 1800, 2490],
            ['NCA1 - NCA1013 - 37 - LCKT', 'NCA101337', 1, 2450, 4290],
            ['NCA1 - NCA1013 - 38 - LCKT', 'NCA101338', 1, 2450, 4290],
            ['NCA1 - NCA1013 - 39 - LCKT', 'NCA101339', 1, 2450, 4290],
            ['NCA1 - NCA1013 - 40 - LCKT', 'NCA101340', 1, 2450, 4290],
            ['NCA1 - NCA1013 - 41 - LCKT', 'NCA101341', 1, 2450, 4290],
            ['NCA1 - NCA100A - 37 - LCKT', 'NCA100A37', 1, 2450, 4290],
            ['NCA1 - NCA100A - 38 - LCKT', 'NCA100A38', 1, 2450, 4290],
            ['NCA1 - NCA100A - 39 - LCKT', 'NCA100A39', 1, 2450, 4290],
            ['NCA1 - NCA100A - 40 - LCKT', 'NCA100A40', 1, 2450, 4290],
            ['NCA1 - NCA100A - 41 - LCKT', 'NCA100A41', 1, 2450, 4290],
            ['NCA1 - NCA100B - 37 - LCKT', 'NCA100B37', 1, 2450, 4290],
            ['NCA1 - NCA100B - 38 - LCKT', 'NCA100B38', 1, 2450, 4290],
            ['NCA1 - NCA100B - 39 - LCKT', 'NCA100B39', 1, 2450, 4290],
            ['NCA1 - NCA100B - 40 - LCKT', 'NCA100B40', 1, 2450, 4290],
            ['NCA1 - NCA100B - 41 - LCKT', 'NCA100B41', 1, 2450, 4290],
        ],
        'courtbox_inventory.json' => [
            ['COURTBOX - CBOXW - 35 - BGTT', 'CBOXW35', 1, 1800, 2490],
            ['COURTBOX - CBOXW - 36 - BGTT', 'CBOXW36', 1, 1800, 2490],
            ['COURTBOX - CBOXW - 37 - BGTT', 'CBOXW37', 1, 1800, 2490],
            ['COURTBOX - CBOXW - 38 - BGTT', 'CBOXW38', 1, 1800, 2490],
            ['COURTBOX - CBOXW - 39 - BGTT', 'CBOXW39', 1, 1800, 2490],
            ['COURTBOX - CBOXW - 40 - BGTT', 'CBOXW40', 1, 1800, 2490],
            ['COURTBOX - CBOXB - 35 - BGTT', 'CBOXB35', 1, 1800, 2490],
            ['COURTBOX - CBOXB - 36 - BGTT', 'CBOXB36', 1, 1800, 2490],
            ['COURTBOX - CBOXB - 37 - BGTT', 'CBOXB37', 1, 1800, 2490],
            ['COURTBOX - CBOXB - 38 - BGTT', 'CBOXB38', 1, 1800, 2490],
            ['COURTBOX - CBOXB - 39 - BGTT', 'CBOXB39', 1, 1800, 2490],
            ['COURTBOX - CBOXB - 40 - BGTT', 'CBOXB40', 1, 1800, 2490],
        ],
        'decksind_kids_decks_inventory.json' => [
            ['DECKSIND-KDIND001-7-LLKT', 'KDIND0017', 1, 2250, 3590],
            ['DECKSIND-KDIND001-8-LLKT', 'KDIND0018', 1, 2250, 3590],
            ['DECKSIND-KDIND001-9-LLKT', 'KDIND0019', 1, 2250, 3590],
            ['DECKSIND-KDIND001-10-LLKT', 'KDIND00110', 1, 2250, 3590],
            ['DECKSIND-KDIND001-11-LLKT', 'KDIND00111', 1, 2250, 3590],
            ['DECKSIND-KDIND002-7-LLKT', 'KDIND0027', 1, 2250, 3590],
            ['DECKSIND-KDIND002-8-LLKT', 'KDIND0028', 1, 2250, 3590],
            ['DECKSIND-KDIND002-9-LLKT', 'KDIND0029', 1, 2250, 3590],
            ['DECKSIND-KDIND002-10-LLKT', 'KDIND00210', 1, 2250, 3590],
            ['DECKSIND-KDIND002-11-LLKT', 'KDIND00211', 1, 2250, 3590],
            ['DECKSIND-KDIND003-7-LLKT', 'KDIND0037', 1, 2250, 3590],
            ['DECKSIND-KDIND003-8-LLKT', 'KDIND0038', 1, 2250, 3590],
            ['DECKSIND-KDIND003-10-LLKT', 'KDIND00310', 1, 2250, 3590],
            ['DECKSIND-KDIND003-11-LLKT', 'KDIND00311', 1, 2250, 3590],
            ['DECKSIND-KDIND004-7-LCTT', 'KDIND0047', 1, 2400, 3890],
            ['DECKSIND-KDIND004-8-LCTT', 'KDIND0048', 1, 2400, 3890],
            ['DECKSIND-KDIND004-10-LCTT', 'KDIND00410', 1, 2400, 3890],
            ['DECKSIND-KDIND004-11-LCTT', 'KDIND00411', 1, 2400, 3890],
            ['DECKSIND-KDIND005-7-LCTT', 'KDIND0057', 1, 2400, 3890],
            ['DECKSIND-KDIND005-9-LCTT', 'KDIND0059', 1, 2400, 3890],
            ['DECKSIND-KDIND005-10-LCTT', 'KDIND00510', 1, 2400, 3890],
            ['DECKSIND-KDIND005-11-LCTT', 'KDIND00511', 1, 2400, 3890],
            ['DECKSIND-KDIND006-7-LCTT', 'KDIND0067', 2, 2400, 3890],
            ['DECKSIND-KDIND006-8-LCTT', 'KDIND0068', 1, 2400, 3890],
            ['DECKSIND-KDIND006-9-LCTT', 'KDIND0069', 2, 2400, 3890],
            ['DECKSIND-KDIND006-10-LCTT', 'KDIND00610', 2, 2400, 3890],
            ['DECKSIND-KDIND006-11-LCTT', 'KDIND00611', 2, 2400, 3890],
            ['DECKSIND-KDIND007-7-LCTT', 'KDIND0077', 1, 2400, 3590],
            ['DECKSIND-KDIND007-8-LCTT', 'KDIND0078', 1, 2400, 3590],
            ['DECKSIND-KDIND007-9-LCTT', 'KDIND0079', 1, 2400, 3590],
            ['DECKSIND-KDIND007-11-LCTT', 'KDIND00711', 1, 2400, 3590],
            ['DECKSIND-KDIND008-7-LCTT', 'KDIND0087', 1, 2400, 3890],
            ['DECKSIND-KDIND008-8-LCTT', 'KDIND0088', 1, 2400, 3890],
            ['DECKSIND-KDIND008-9-LCTT', 'KDIND0089', 1, 2400, 3890],
            ['DECKSIND-KDIND008-10-LCTT', 'KDIND00810', 1, 2400, 3890],
            ['DECKSIND-KDIND008-11-LCTT', 'KDIND00811', 1, 2400, 3890],
            ['DECKSIND-KDIND009-7-LLKT', 'KDIND0097', 1, 2250, 3590],
            ['DECKSIND-KDIND009-8-LLKT', 'KDIND0098', 1, 2250, 3590],
            ['DECKSIND-KDIND009-9-LLKT', 'KDIND0099', 1, 2250, 3590],
            ['DECKSIND-KDIND009-10-LLKT', 'KDIND00910', 1, 2250, 3590],
            ['DECKSIND-KDIND009-11-LLKT', 'KDIND00911', 1, 2250, 3590],
            ['DECKSIND-KDIND010-7-LLKT', 'KDIND0107', 1, 2250, 3590],
            ['DECKSIND-KDIND010-8-LLKT', 'KDIND0108', 1, 2250, 3590],
            ['DECKSIND-KDIND010-10-LLKT', 'KDIND01010', 1, 2250, 3590],
            ['DECKSIND-KDIND010-11-LLKT', 'KDIND01011', 1, 2250, 3590],
            ['DECKSIND-KDIND011-7-LLKT', 'KDIND0117', 1, 2250, 3590],
            ['DECKSIND-KDIND011-8-LLKT', 'KDIND0118', 1, 2250, 3590],
            ['DECKSIND-KDIND011-9-LLKT', 'KDIND0119', 1, 2250, 3590],
            ['DECKSIND-KDIND011-10-LLKT', 'KDIND01110', 1, 2250, 3590],
            ['DECKSIND-KDIND011-11-LLKT', 'KDIND01111', 1, 2250, 3590],
            ['DECKSIND-KDIND012-7-LLKT', 'KDIND0127', 1, 2250, 3590],
            ['DECKSIND-KDIND012-9-LLKT', 'KDIND0129', 1, 2250, 3590],
            ['DECKSIND-KDIND012-10-LLKT', 'KDIND01210', 1, 2250, 3590],
            ['DECKSIND-KDIND012-11-LLKT', 'KDIND01211', 1, 2250, 3590],
        ],
        'courtind_ladies_court_shoes_inventory.json' => [
            ['COURTIND - CIND001 - 8 - LKTO', 'CIND0018', 1, 2500, 3950],
            ['COURTIND - CIND001 - 9 - LKTO', 'CIND0019', 1, 2500, 3950],
            ['COURTIND - CIND001 - 10 - LKTO', 'CIND00110', 1, 2500, 3950],
            ['COURTIND - CIND001 - 11 - LKTO', 'CIND00111', 1, 2500, 3950],
            ['COURTIND - CIND001 - 12 - LKTO', 'CIND00112', 1, 2500, 3950],
            ['COURTIND - CIND001 - 13 - LKTO', 'CIND00113', 1, 2500, 3950],
            ['COURTIND - CIND001 - 14 - LKTO', 'CIND00114', 1, 2500, 3950],
            ['COURTIND - CIND002 - 7 - LKTO', 'CIND0027', 1, 2500, 3950],
            ['COURTIND - CIND002 - 9 - LKTO', 'CIND0029', 1, 2500, 3950],
            ['COURTIND - CIND002 - 10 - LKTO', 'CIND00210', 1, 2500, 3950],
            ['COURTIND - CIND002 - 11 - LKTO', 'CIND00211', 1, 2500, 3950],
            ['COURTIND - CIND002 - 12 - LKTO', 'CIND00212', 1, 2500, 3950],
            ['COURTIND - CIND002 - 13 - LKTO', 'CIND00213', 1, 2500, 3950],
            ['COURTIND - CIND003 - 10 - CLKT', 'CIND00310', 1, 4250, 6690],
            ['COURTIND - CIND003 - 11 - CLKT', 'CIND00311', 1, 4250, 6690],
            ['COURTIND - CIND003 - 12 - CLKT', 'CIND00312', 1, 4250, 6690],
            ['COURTIND - CIND003 - 13 - CLKT', 'CIND00313', 1, 4250, 6690],
            ['COURTIND - CIND003 - 14 - CLKT', 'CIND00314', 1, 4250, 6690],
            ['COURTIND - CIND004 - 37 - LCKT', 'CIND00437', 1, 2450, 3690],
            ['COURTIND - CIND004 - 38 - LCKT', 'CIND00438', 1, 2450, 3690],
            ['COURTIND - CIND004 - 39 - LCKT', 'CIND00439', 1, 2450, 3690],
            ['COURTIND - CIND004 - 40 - LCKT', 'CIND00440', 1, 2450, 3690],
            ['COURTIND - CIND004 - 41 - LCKT', 'CIND00441', 1, 2450, 3690],
            ['COURTIND - CIND004 - 42 - LCKT', 'CIND00442', 1, 2450, 3690],
            ['COURTIND - CIND005 - 37 - LITT', 'CIND00537', 1, 2700, 3890],
            ['COURTIND - CIND005 - 38 - LITT', 'CIND00538', 1, 2700, 3890],
            ['COURTIND - CIND005 - 39 - LITT', 'CIND00539', 2, 2700, 3890],
            ['COURTIND - CIND005 - 40 - LITT', 'CIND00540', 1, 2700, 3890],
            ['COURTIND - CIND005 - 41 - LITT', 'CIND00541', 1, 2700, 3890],
            ['COURTIND - CIND006 - 37 - LITT', 'CIND00637', 1, 2700, 3890],
            ['COURTIND - CIND006 - 38 - LITT', 'CIND00638', 1, 2700, 3890],
            ['COURTIND - CIND006 - 39 - LITT', 'CIND00639', 2, 2700, 3890],
            ['COURTIND - CIND006 - 40 - LITT', 'CIND00640', 1, 2700, 3890],
            ['COURTIND - CIND006 - 41 - LITT', 'CIND00641', 1, 2700, 3890],
            ['COURTIND - CIND007 - 37 - LITT', 'CIND00737', 1, 2700, 3890],
            ['COURTIND - CIND007 - 38 - LITT', 'CIND00738', 1, 2700, 3890],
            ['COURTIND - CIND007 - 39 - LITT', 'CIND00739', 2, 2700, 3890],
            ['COURTIND - CIND007 - 40 - LITT', 'CIND00740', 1, 2700, 3890],
            ['COURTIND - CIND007 - 41 - LITT', 'CIND00741', 1, 2700, 3890],
            ['COURTIND - CIND008 - 10 - CLKT', 'CIND00810', 1, 4250, 6690],
            ['COURTIND - CIND008 - 11 - CLKT', 'CIND00811', 1, 4250, 6690],
            ['COURTIND - CIND008 - 12 - CLKT', 'CIND00812', 1, 4250, 6690],
            ['COURTIND - CIND008 - 13 - CLKT', 'CIND00813', 1, 4250, 6690],
            ['COURTIND - CIND008 - 14 - CLKT', 'CIND00814', 1, 4250, 6690],
            ['COURTIND - CIND009 - 36 - LCKT', 'CIND00936', 1, 2450, 3790],
            ['COURTIND - CIND009 - 37 - LCKT', 'CIND00937', 1, 2450, 3790],
            ['COURTIND - CIND009 - 38 - LCKT', 'CIND00938', 1, 2450, 3790],
            ['COURTIND - CIND009 - 39 - LCKT', 'CIND00939', 1, 2450, 3790],
            ['COURTIND - CIND009 - 40 - LCKT', 'CIND00940', 1, 2450, 3790],
            ['COURTIND - CIND009 - 41 - LCKT', 'CIND00941', 1, 2450, 3790],
            ['COURTIND - CIND010 - 37 - LCKT', 'CIND01037', 1, 2450, 3790],
            ['COURTIND - CIND010 - 38 - LCKT', 'CIND01038', 1, 2450, 3790],
            ['COURTIND - CIND010 - 39 - LCKT', 'CIND01039', 1, 2450, 3790],
            ['COURTIND - CIND010 - 41 - LCKT', 'CIND01041', 1, 2450, 3790],
            ['COURTIND - CIND010 - 42 - LCKT', 'CIND01042', 2, 2450, 3790],
            ['COURTIND - CIND011 - 37 - LCKT', 'CIND01137', 1, 2450, 3690],
            ['COURTIND - CIND011 - 38 - LCKT', 'CIND01138', 1, 2450, 3690],
            ['COURTIND - CIND011 - 39 - LCKT', 'CIND01139', 1, 2450, 3690],
            ['COURTIND - CIND011 - 40 - LCKT', 'CIND01140', 1, 2450, 3690],
            ['COURTIND - CIND011 - 41 - LCKT', 'CIND01141', 1, 2450, 3690],
            ['COURTIND - CIND011 - 42 - LCKT', 'CIND01142', 1, 2450, 3690],
            ['COURTIND - CIND012 - 37 - LCKT', 'CIND01237', 1, 2450, 3690],
            ['COURTIND - CIND012 - 38 - LCKT', 'CIND01238', 1, 2450, 3690],
            ['COURTIND - CIND012 - 39 - LCKT', 'CIND01239', 1, 2450, 3690],
            ['COURTIND - CIND012 - 40 - LCKT', 'CIND01240', 1, 2450, 3690],
            ['COURTIND - CIND012 - 41 - LCKT', 'CIND01241', 1, 2450, 3690],
            ['COURTIND - CIND012 - 42 - LCKT', 'CIND01242', 1, 2450, 3690],
            ['COURTIND - CIND013 - 37 - LCKT', 'CIND01337', 1, 2450, 3690],
            ['COURTIND - CIND013 - 38 - LCKT', 'CIND01338', 1, 2450, 3690],
            ['COURTIND - CIND013 - 39 - LCKT', 'CIND01339', 1, 2450, 3690],
            ['COURTIND - CIND013 - 40 - LCKT', 'CIND01340', 1, 2450, 3690],
            ['COURTIND - CIND013 - 41 - LCKT', 'CIND01341', 1, 2450, 3690],
            ['COURTIND - CIND013 - 42 - LCKT', 'CIND01342', 1, 2450, 3690],
            ['COURTIND - CIND014 - 37 - LCKT', 'CIND01437', 1, 2450, 3690],
            ['COURTIND - CIND014 - 38 - LCKT', 'CIND01438', 1, 2450, 3690],
            ['COURTIND - CIND014 - 39 - LCKT', 'CIND01439', 1, 2450, 3690],
            ['COURTIND - CIND014 - 40 - LCKT', 'CIND01440', 1, 2450, 3690],
            ['COURTIND - CIND014 - 41 - LCKT', 'CIND01441', 1, 2450, 3690],
            ['COURTIND - CIND014 - 42 - LCKT', 'CIND01442', 1, 2450, 3690],
            ['COURTIND - CIND015 - 37 - LCKT', 'CIND01537', 1, 2450, 3790],
            ['COURTIND - CIND015 - 38 - LCKT', 'CIND01538', 1, 2450, 3790],
            ['COURTIND - CIND015 - 39 - LCKT', 'CIND01539', 1, 2450, 3790],
            ['COURTIND - CIND015 - 40 - LCKT', 'CIND01540', 1, 2450, 3790],
            ['COURTIND - CIND015 - 41 - LCKT', 'CIND01541', 1, 2450, 3790],
            ['COURTIND - CIND015 - 42 - LCKT', 'CIND01542', 1, 2450, 3790],
        ],
        'ladies_heels_inventory.json' => [
            ['FC - FC001 - 37 - LHGT', 'FC00137', 1, 2980, 4890],
            ['FC - FC001 - 38 - LHGT', 'FC00138', 1, 2980, 4890],
            ['FC - FC001 - 39 - LHGT', 'FC00139', 2, 2980, 4890],
            ['FC - FC001 - 40 - LHGT', 'FC00140', 1, 2980, 4890],
            ['TANYAS - TY001 - 36 - ABLT', 'TY00136', 1, 3120, 4990],
            ['TANYAS - TY001 - 37 - ABLT', 'TY00137', 1, 3120, 4990],
            ['TANYAS - TY001 - 38 - ABLT', 'TY00138', 1, 3120, 4990],
            ['TANYAS - TY001 - 39 - ABLT', 'TY00139', 1, 3120, 4990],
            ['TANYAS - TY001 - 40 - ABLT', 'TY00140', 1, 3120, 4990],
            ['TANYAS - TY001 - 41 - ABLT', 'TY00141', 1, 3120, 4990],
            ['F67 - F67001 - 36 - LHOT', 'F670136', 1, 2900, 7290],
            ['F67 - F67001 - 37 - LHOT', 'F670137', 1, 2900, 7290],
            ['F67 - F67001 - 38 - LHOT', 'F670138', 1, 2900, 7290],
            ['F67 - F67001 - 39 - LHOT', 'F670139', 1, 2900, 7290],
            ['F67 - F67001 - 40 - LHOT', 'F670140', 1, 2900, 7290],
            ['F67 - F67001 - 41 - LHOT', 'F670141', 1, 2900, 7290],
            ['MOHISHA - MS001 - 7 - ACOT', 'MS0017', 1, 3400, 6990],
            ['MOHISHA - MS001 - 8 - ACOT', 'MS0018', 2, 3400, 6990],
            ['MOHISHA - MS001 - 9 - ACOT', 'MS0019', 2, 3400, 6990],
            ['MOHISHA - MS001 - 10 - ACOT', 'MS00110', 1, 3400, 6990],
            ['NLF - NLF001 - 7 - KKOT', 'NLF0017', 1, 5500, 9590],
            ['NLF - NLF001 - 8 - KKOT', 'NLF0018', 1, 5500, 9590],
        ],
    ];

    public function up(): void
    {
        $tenant = Tenant::query()->find(self::TENANT_ID);
        if ($tenant === null) {
            return; // This client-specific import must not block other installations.
        }
        if (strcasecmp(trim($tenant->name), 'SHOE LALA') !== 0) {
            throw new RuntimeException('Tenant 10 is not SHOE LALA; opening inventory was not imported.');
        }

        // Verify every file and cross-file identifier before making any write.
        $datasets = [];
        $allSkus = [];
        $allBarcodes = [];
        foreach (self::SOURCES as $source) {
            $items = $this->sourceItems($source);
            foreach ($items as $item) {
                $sku = $this->skuFor($item['item_name']);
                $barcode = $item['barcode'];
                if (isset($allSkus[$sku]) || isset($allBarcodes[$barcode])) {
                    throw new RuntimeException("Duplicate SKU or barcode across supplied inventory files: {$sku} / {$barcode}.");
                }
                $allSkus[$sku] = true;
                $allBarcodes[$barcode] = true;
            }
            $datasets[] = ['source' => $source, 'items' => $items];
        }

        app(CurrentContext::class)->runForTenant($tenant, function () use ($datasets): void {
            $branches = Branch::query()->where('is_active', true)->get();
            if ($branches->count() !== 1) {
                throw new RuntimeException('SHOE LALA must have exactly one active branch before importing opening stock.');
            }
            $branch = $branches->first();

            $admin = User::query()
                ->where('status', User::STATUS_ACTIVE)
                ->whereHas('roles', fn ($query) => $query->where('is_full_admin', true)->where('is_active', true))
                ->orderBy('id')
                ->first();
            if ($admin === null) {
                throw new RuntimeException('SHOE LALA needs an active full administrator to confirm the opening-stock GRNs.');
            }

            $unit = UnitOfMeasure::findByCode(UnitOfMeasure::EACH);
            if ($unit === null || Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE) === null) {
                throw new RuntimeException('SHOE LALA is missing the EACH unit or active stock-batch status.');
            }

            $previousUser = Auth::guard('web')->user();
            Auth::guard('web')->login($admin);
            try {
                DB::transaction(function () use ($datasets, $branch, $admin, $unit): void {
                    $categories = [];
                    $grns = app(GrnService::class);

                    foreach ($datasets as ['source' => $source, 'items' => $items]) {
                        [$file, $mainName, $subName, $rowCount, $unitCount, $reference] = $source;
                        if ($this->alreadyReceived($reference, $rowCount, $unitCount)) {
                            continue;
                        }

                        $categoryKey = $mainName.'>'.$subName;
                        if (! isset($categories[$categoryKey])) {
                            $main = MainCategory::query()->firstOrCreate(
                                ['name' => $mainName],
                                ['sort_code' => SortCodeGenerator::generate(MainCategory::class, $mainName, 'CAT'), 'is_active' => true, 'is_system' => false],
                            );
                            if (! $main->is_active || $main->is_system) {
                                throw new RuntimeException("Category {$mainName} is inactive or reserved for system use.");
                            }
                            $categories[$categoryKey] = SubCategory::query()->firstOrCreate(
                                ['main_category_id' => $main->id, 'name' => $subName],
                                ['sort_code' => SortCodeGenerator::generate(SubCategory::class, $subName, 'SUB'), 'is_active' => true],
                            );
                            if (! $categories[$categoryKey]->is_active) {
                                throw new RuntimeException("Subcategory {$subName} is inactive.");
                            }
                        }
                        $sub = $categories[$categoryKey];

                        $lines = [];
                        foreach ($items as $item) {
                            $sku = $this->skuFor($item['item_name']);
                            $barcode = $item['barcode'];
                            $product = Product::query()->withTrashed()->where('sku', $sku)->first();
                            $barcodeOwner = Product::query()->withTrashed()->where('barcode', $barcode)->first();

                            if ($product !== null) {
                                if ($product->trashed() || ! $product->is_active || $product->name !== $item['item_name']
                                    || $product->barcode !== $barcode || (int) $product->main_category_id !== (int) $sub->main_category_id
                                    || (int) $product->sub_category_id !== $sub->id || (int) $product->base_unit_id !== $unit->id) {
                                    throw new RuntimeException("Existing product {$sku} does not match {$file}.");
                                }
                            } else {
                                if ($barcodeOwner !== null) {
                                    throw new RuntimeException("Barcode {$barcode} already belongs to another SHOE LALA product.");
                                }
                                $product = Product::query()->create([
                                    'name' => $item['item_name'],
                                    'sku' => $sku,
                                    'barcode' => $barcode,
                                    'main_category_id' => $sub->main_category_id,
                                    'sub_category_id' => $sub->id,
                                    'base_unit_id' => $unit->id,
                                    'is_active' => true,
                                    'vat_rate' => 0,
                                ] + $unit->trackingDefaults());
                            }

                            $lines[] = [
                                'product_id' => $product->id,
                                'quantity' => $item['quantity'],
                                'unit_cost' => $item['purchase_price'],
                                'sale_price' => $item['selling_price'],
                            ];
                        }

                        foreach (array_chunk($lines, self::CHUNK_SIZE) as $index => $chunk) {
                            $grn = $grns->create([
                                'branch_id' => $branch->id,
                                'reference' => $reference.'-'.str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
                                'note' => "Opening stock from {$file}. No supplier payable was created.",
                            ], $chunk);
                            $grns->confirm($grn, $admin->id);
                        }
                    }
                });
            } finally {
                $previousUser === null ? Auth::guard('web')->logout() : Auth::guard('web')->login($previousUser);
            }
        });
    }

    /** @param array{string,string,string,int,int,string} $source */
    private function sourceItems(array $source): array
    {
        [$file, $mainName, $subName, $expectedRows, $expectedUnits] = $source;
        $packed = self::ITEMS[$file] ?? null;
        $items = is_array($packed) ? array_map(static fn (array $row): array => [
            'main_category' => $mainName,
            'subcategory' => $subName,
            'item_name' => $row[0],
            'barcode' => $row[1],
            'quantity' => $row[2],
            'purchase_price' => $row[3],
            'selling_price' => $row[4],
        ], $packed) : null;
        if (! is_array($items) || ! array_is_list($items) || count($items) !== $expectedRows) {
            throw new RuntimeException("{$file} must contain exactly {$expectedRows} inventory rows.");
        }

        $names = [];
        $barcodes = [];
        $quantity = 0;
        foreach ($items as $item) {
            if (! is_array($item) || ($item['main_category'] ?? null) !== $mainName
                || ($item['subcategory'] ?? null) !== $subName
                || ! is_string($item['item_name'] ?? null) || trim($item['item_name']) === ''
                || strlen($item['item_name']) > 200 || strlen($this->skuFor($item['item_name'])) > 60
                || ! is_string($item['barcode'] ?? null) || trim($item['barcode']) === ''
                || strlen($item['barcode']) > 50
                || ! is_int($item['quantity'] ?? null) || $item['quantity'] <= 0
                || ! is_numeric($item['purchase_price'] ?? null) || $item['purchase_price'] <= 0
                || ! is_numeric($item['selling_price'] ?? null) || $item['selling_price'] <= 0) {
                throw new RuntimeException("{$file} contains an invalid inventory row.");
            }
            $names[] = $this->skuFor($item['item_name']);
            $barcodes[] = $item['barcode'];
            $quantity += $item['quantity'];
        }
        if (count(array_unique($names)) !== $expectedRows || count(array_unique($barcodes)) !== $expectedRows || $quantity !== $expectedUnits) {
            throw new RuntimeException("{$file} has duplicate identifiers or an unexpected stock total.");
        }

        return $items;
    }

    private function skuFor(string $name): string
    {
        return strtoupper(preg_replace('/\s+/', '-', preg_replace('/\s*-\s*/', '-', trim($name))));
    }

    /** Check a complete receipt, and refuse to treat a partial receipt as finished. */
    private function alreadyReceived(string $reference, int $rowCount, int $unitCount): bool
    {
        $expected = [];
        for ($index = 1; $index <= (int) ceil($rowCount / self::CHUNK_SIZE); $index++) {
            $expected[] = $reference.'-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT);
        }
        $existing = Grn::query()->where('reference', 'like', $reference.'-%')->get();
        if ($existing->isEmpty()) {
            return false;
        }

        $actual = $existing->pluck('reference')->sort()->values()->all();
        $lineQuery = DB::table('grn_items')->where('tenant_id', self::TENANT_ID)->whereIn('grn_id', $existing->pluck('id'));
        if ($actual !== $expected
            || ! $existing->every(fn (Grn $grn) => $grn->grn_status_id === GrnStatus::CONFIRMED)
            || (clone $lineQuery)->count() !== $rowCount
            || (float) $lineQuery->sum('quantity') !== (float) $unitCount) {
            throw new RuntimeException("A partial opening-stock GRN exists for {$reference}; review it before retrying.");
        }

        return true;
    }

    public function down(): void
    {
        // Posted stock may already have been sold or transferred. Deleting its
        // GRNs, lots, and products would corrupt the immutable stock ledger.
        $query = DB::table('grns')->where('tenant_id', self::TENANT_ID)->where(function ($query): void {
            foreach (self::SOURCES as $source) {
                $query->orWhere('reference', 'like', $source[5].'-%');
            }
        });
        if ($query->exists()) {
            throw new RuntimeException('SHOE LALA opening stock cannot be rolled back automatically after posting.');
        }
    }
};

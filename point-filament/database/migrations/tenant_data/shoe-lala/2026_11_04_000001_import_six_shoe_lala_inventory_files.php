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

/** Six supplied inventory lists, received into SHOE LALA's opening stock. */
return new class extends Migration
{
    private const TENANT_ID = 10;

    private const CHUNK_SIZE = 75;

    /** Source name, main category, subcategory, rows, units, GRN reference prefix. */
    private const SOURCES = [
        ['nicey_ladies_heels_inventory.json', 'LADIES', 'HEELS', 48, 80, 'NICEY-T10-OPENING'],
        ['gambol_kito_gents_slippers_inventory.json', 'GENTS', 'SLIPPERS', 44, 60, 'GKITO-T10-OPENING'],
        ['gambol_gents_chapels_inventory.json', 'GENTS', 'CHAPELS', 35, 42, 'GCHAP-T10-OPENING'],
        ['aeromax_kids_decks_inventory.json', 'KIDS', 'DECKS', 6, 6, 'AERO-T10-OPENING'],
        ['kids_boys_shoes_inventory.json', 'KIDS', 'KIDS BOYS SHOES', 40, 43, 'KBOYS-T10-OPENING'],
        ['kids_girls_shoes_inventory.json', 'KIDS', 'KIDS GIRLS SHOES', 37, 37, 'KGIRLS-T10-OPENING'],
    ];

    /** Reviewed source rows: name, barcode, quantity, purchase price, selling price. */
    private const ITEMS = [
        'nicey_ladies_heels_inventory.json' => [
            ['NICEY - P20BR - 36 - BCTT - BR', 'P20BR36', 1, 1400, 1990],
            ['NICEY - P20BR - 37 - BCTT - BR', 'P20BR37', 2, 1400, 1990],
            ['NICEY - P20BR - 38 - BCTT - BR', 'P20BR38', 2, 1400, 1990],
            ['NICEY - P20BR - 39 - BCTT - BR', 'P20BR39', 2, 1400, 1990],
            ['NICEY - P20BR - 40 - BCTT - BR', 'P20BR40', 2, 1400, 1990],
            ['NICEY - P20BR - 41 - BCTT - BR', 'P20BR41', 1, 1400, 1990],
            ['NICEY - P34BG - 36 - BCTT - BG', 'P34BG36', 1, 1400, 1990],
            ['NICEY - P34BG - 37 - BCTT - BG', 'P34BG37', 2, 1400, 1990],
            ['NICEY - P34BG - 38 - BCTT - BG', 'P34BG38', 2, 1400, 1990],
            ['NICEY - P34BG - 39 - BCTT - BG', 'P34BG39', 2, 1400, 1990],
            ['NICEY - P34BG - 40 - BCTT - BG', 'P34BG40', 2, 1400, 1990],
            ['NICEY - P34BG - 41 - BCTT - BG', 'P34BG41', 1, 1400, 1990],
            ['NICEY - P46BG - 36 - BCTT - BG', 'P46BG36', 1, 1400, 1990],
            ['NICEY - P46BG - 37 - BCTT - BG', 'P46BG37', 2, 1400, 1990],
            ['NICEY - P46BG - 38 - BCTT - BG', 'P46BG38', 2, 1400, 1990],
            ['NICEY - P46BG - 39 - BCTT - BG', 'P46BG39', 2, 1400, 1990],
            ['NICEY - P46BG - 40 - BCTT - BG', 'P46BG40', 2, 1400, 1990],
            ['NICEY - P46BG - 41 - BCTT - BG', 'P46BG41', 1, 1400, 1990],
            ['NICEY - P50BG - 36 - BCTT - BG', 'P50BG36', 1, 1400, 1990],
            ['NICEY - P50BG - 37 - BCTT - BG', 'P50BG37', 2, 1400, 1990],
            ['NICEY - P50BG - 38 - BCTT - BG', 'P50BG38', 2, 1400, 1990],
            ['NICEY - P50BG - 39 - BCTT - BG', 'P50BG39', 2, 1400, 1990],
            ['NICEY - P50BG - 40 - BCTT - BG', 'P50BG40', 2, 1400, 1990],
            ['NICEY - P50BG - 41 - BCTT - BG', 'P50BG41', 1, 1400, 1990],
            ['NICEY - P50BL - 36 - BCTT - BL', 'P50BL36', 1, 1400, 1990],
            ['NICEY - P50BL - 37 - BCTT - BL', 'P50BL37', 2, 1400, 1990],
            ['NICEY - P50BL - 38 - BCTT - BL', 'P50BL38', 2, 1400, 1990],
            ['NICEY - P50BL - 39 - BCTT - BL', 'P50BL39', 2, 1400, 1990],
            ['NICEY - P50BL - 40 - BCTT - BL', 'P50BL40', 2, 1400, 1990],
            ['NICEY - P50BL - 41 - BCTT - BL', 'P50BL41', 1, 1400, 1990],
            ['NICEY - P62BL - 36 - BCTT - BL', 'P62BL36', 1, 1400, 1990],
            ['NICEY - P62BL - 37 - BCTT - BL', 'P62BL37', 2, 1400, 1990],
            ['NICEY - P62BL - 38 - BCTT - BL', 'P62BL38', 2, 1400, 1990],
            ['NICEY - P62BL - 39 - BCTT - BL', 'P62BL39', 2, 1400, 1990],
            ['NICEY - P62BL - 40 - BCTT - BL', 'P62BL40', 2, 1400, 1990],
            ['NICEY - P62BL - 41 - BCTT - BL', 'P62BL41', 1, 1400, 1990],
            ['NICEY - P65BG - 36 - BCTT - BG', 'P65BG36', 1, 1400, 1990],
            ['NICEY - P65BG - 37 - BCTT - BG', 'P65BG37', 2, 1400, 1990],
            ['NICEY - P65BG - 38 - BCTT - BG', 'P65BG38', 2, 1400, 1990],
            ['NICEY - P65BG - 39 - BCTT - BG', 'P65BG39', 2, 1400, 1990],
            ['NICEY - P65BG - 40 - BCTT - BG', 'P65BG40', 2, 1400, 1990],
            ['NICEY - P65BG - 41 - BCTT - BG', 'P65BG41', 1, 1400, 1990],
            ['NICEY - P65BL - 36 - BCTT - BL', 'P65BL36', 1, 1400, 1990],
            ['NICEY - P65BL - 37 - BCTT - BL', 'P65BL37', 2, 1400, 1990],
            ['NICEY - P65BL - 38 - BCTT - BL', 'P65BL38', 2, 1400, 1990],
            ['NICEY - P65BL - 39 - BCTT - BL', 'P65BL39', 2, 1400, 1990],
            ['NICEY - P65BL - 40 - BCTT - BL', 'P65BL40', 2, 1400, 1990],
            ['NICEY - P65BL - 41 - BCTT - BL', 'P65BL41', 1, 1400, 1990],
        ],
        'gambol_kito_gents_slippers_inventory.json' => [
            ['GAMBOL - GM11455BL - 40 - CHTO - BL', 'GM11455BL40', 2, 4900, 6790],
            ['GAMBOL - GM11455BL - 41 - CHTO - BL', 'GM11455BL41', 1, 4900, 6790],
            ['GAMBOL - GM11455BL - 42 - CHTO - BL', 'GM11455BL42', 2, 4900, 6790],
            ['GAMBOL - GM11455BL - 43 - CHTO - BL', 'GM11455BL43', 1, 4900, 6790],
            ['GAMBOL - GM11455BU - 40 - CHTO - BU', 'GM11455BU40', 1, 4900, 6790],
            ['GAMBOL - GM11455BU - 41 - CHTO - BU', 'GM11455BU41', 1, 4900, 6790],
            ['GAMBOL - GM11455BU - 42 - CHTO - BU', 'GM11455BU42', 2, 4900, 6790],
            ['GAMBOL - GM11455BU - 43 - CHTO - BU', 'GM11455BU43', 1, 4900, 6790],
            ['GAMBOL - GM11455BU - 44 - CHTO - BU', 'GM11455BU44', 1, 4900, 6790],
            ['GAMBOL - GM11455DGR - 40 - CHTO - DGR', 'GM11455DGR40', 1, 4900, 6790],
            ['GAMBOL - GM11455DGR - 41 - CHTO - DGR', 'GM11455DGR41', 2, 4900, 6790],
            ['GAMBOL - GM11455DGR - 42 - CHTO - DGR', 'GM11455DGR42', 2, 4900, 6790],
            ['GAMBOL - GM11455DGR - 43 - CHTO - DGR', 'GM11455DGR43', 1, 4900, 6790],
            ['GAMBOL - GM11427BL - 40 - CNKT - BL', 'GM11427BL40', 2, 4650, 6290],
            ['GAMBOL - GM11427BL - 41 - CNKT - BL', 'GM11427BL41', 2, 4650, 6290],
            ['GAMBOL - GM11427BL - 42 - CNKT - BL', 'GM11427BL42', 1, 4650, 6290],
            ['GAMBOL - GM11427BL - 43 - CNKT - BL', 'GM11427BL43', 1, 4650, 6290],
            ['GAMBOL - GM11220GR - 40 - CATT - GR', 'GM11220GR40', 1, 4300, 5890],
            ['GAMBOL - GM11220GR - 41 - CATT - GR', 'GM11220GR41', 1, 4300, 5890],
            ['GAMBOL - GM11220GR - 42 - CATT - GR', 'GM11220GR42', 2, 4300, 5890],
            ['GAMBOL - GM11220GR - 43 - CATT - GR', 'GM11220GR43', 1, 4300, 5890],
            ['GAMBOL - GM11220GR - 44 - CATT - GR', 'GM11220GR44', 1, 4300, 5890],
            ['GAMBOL - GM11220DBR - 40 - CATT - DBR', 'GM11220DBR40', 1, 4300, 5890],
            ['GAMBOL - GM11220DBR - 41 - CATT - DBR', 'GM11220DBR41', 1, 4300, 5890],
            ['GAMBOL - GM11220DBR - 42 - CATT - DBR', 'GM11220DBR42', 2, 4300, 5890],
            ['GAMBOL - GM11220DBR - 43 - CATT - DBR', 'GM11220DBR43', 1, 4300, 5890],
            ['GAMBOL - GM11220DBR - 44 - CATT - DBR', 'GM11220DBR44', 1, 4300, 5890],
            ['GAMBOL - GM11220BL - 40 - CATT - BL', 'GM11220BL40', 1, 4300, 5890],
            ['GAMBOL - GM11220BL - 41 - CATT - BL', 'GM11220BL41', 2, 4300, 5890],
            ['GAMBOL - GM11220BL - 42 - CATT - BL', 'GM11220BL42', 2, 4300, 5890],
            ['GAMBOL - GM11220BL - 43 - CATT - BL', 'GM11220BL43', 1, 4300, 5890],
            ['GAMBOL - GM11220N - 40 - CATT - N', 'GM11220N40', 1, 4300, 5890],
            ['GAMBOL - GM11220N - 41 - CATT - N', 'GM11220N41', 1, 4300, 5890],
            ['GAMBOL - GM11220N - 42 - CATT - N', 'GM11220N42', 2, 4300, 5890],
            ['GAMBOL - GM11220N - 43 - CATT - N', 'GM11220N43', 1, 4300, 5890],
            ['GAMBOL - GM11220N - 44 - CATT - N', 'GM11220N44', 1, 4300, 5890],
            ['KITO - AA124MN - 40 - CAKT - BL', 'AA124MN40', 1, 4350, 5890],
            ['KITO - AA124MN - 41 - CAKT - BL', 'AA124MN41', 2, 4350, 5890],
            ['KITO - AA124MN - 42 - CAKT - BL', 'AA124MN42', 2, 4350, 5890],
            ['KITO - AA124MN - 43 - CAKT - BL', 'AA124MN43', 1, 4350, 5890],
            ['KITO - AAA124MBL - 40 - CAKT - BL', 'AA124MBL40', 1, 4350, 5890],
            ['KITO - AAA124MBL - 41 - CAKT - BL', 'AA124MBL41', 2, 4350, 5890],
            ['KITO - AAA124MBL - 42 - CAKT - BL', 'AA124MBL42', 2, 4350, 5890],
            ['KITO - AAA124MBL - 43 - CAKT - BL', 'AA124MBL43', 1, 4350, 5890],
        ],
        'gambol_gents_chapels_inventory.json' => [
            ['GAMBOL - GM42206N - 40 - AHKT - N', 'GM42206N40', 1, 3950, 5490],
            ['GAMBOL - GM42206N - 41 - AHKT - N', 'GM42206N41', 1, 3950, 5490],
            ['GAMBOL - GM42206N - 42 - AHKT - N', 'GM42206N42', 2, 3950, 5490],
            ['GAMBOL - GM42206N - 43 - AHKT - N', 'GM42206N43', 1, 3950, 5490],
            ['GAMBOL - GM42206N - 44 - AHKT - N', 'GM42206N44', 1, 3950, 5490],
            ['GAMBOL - GM42206BR - 40 - AHKT - BR', 'GM42206BR40', 1, 3950, 5490],
            ['GAMBOL - GM42206BR - 41 - AHKT - BR', 'GM42206BR41', 1, 3950, 5490],
            ['GAMBOL - GM42206BR - 42 - AHKT - BR', 'GM42206BR42', 2, 3950, 5490],
            ['GAMBOL - GM42206BR - 43 - AHKT - BR', 'GM42206BR43', 1, 3950, 5490],
            ['GAMBOL - GM42206BR - 44 - AHKT - BR', 'GM42206BR44', 1, 3950, 5490],
            ['GAMBOL - GM42206G - 40 - AHKT - G', 'GM42206G40', 1, 3950, 5490],
            ['GAMBOL - GM42206G - 41 - AHKT - G', 'GM42206G41', 1, 3950, 5490],
            ['GAMBOL - GM42206G - 42 - AHKT - G', 'GM42206G42', 2, 3950, 5490],
            ['GAMBOL - GM42206G - 43 - AHKT - G', 'GM42206G43', 1, 3950, 5490],
            ['GAMBOL - GM42206G - 44 - AHKT - G', 'GM42206G44', 1, 3950, 5490],
            ['GAMBOL - GM43127GR - 40 - CHTO - GR', 'GM43127GR40', 1, 4900, 7490],
            ['GAMBOL - GM43127GR - 41 - CHTO - GR', 'GM43127GR41', 1, 4900, 7490],
            ['GAMBOL - GM43127GR - 42 - CHTO - GR', 'GM43127GR42', 2, 4900, 7490],
            ['GAMBOL - GM43127GR - 43 - CHTO - GR', 'GM43127GR43', 1, 4900, 7490],
            ['GAMBOL - GM43127GR - 44 - CHTO - GR', 'GM43127GR44', 1, 4900, 7490],
            ['GAMBOL - G2206DBR - 40 - AKKT - DBR', 'G42214DBR40', 1, 3550, 5490],
            ['GAMBOL - G2206DBR - 41 - AKKT - DBR', 'G42214DBR41', 1, 3550, 5490],
            ['GAMBOL - G2206DBR - 42 - AKKT - DBR', 'G42214DBR42', 2, 3550, 5490],
            ['GAMBOL - G2206DBR - 43 - AKKT - DBR', 'G42214DBR43', 1, 3550, 5490],
            ['GAMBOL - G2206DBR - 44 - AKKT - DBR', 'G42214DBR44', 1, 3550, 5490],
            ['GAMBOL - G2206NBL - 40 - CHTO - BL', 'GM43127BL40', 1, 4900, 7490],
            ['GAMBOL - G2206NBL - 41 - CHTO - BL', 'GM43127BL41', 1, 4900, 7490],
            ['GAMBOL - G2206NBL - 42 - CHTO - BL', 'GM43127BL42', 2, 4900, 7490],
            ['GAMBOL - G2206NBL - 43 - CHTO - BL', 'GM43127BL43', 1, 4900, 7490],
            ['GAMBOL - G2206NBL - 44 - CHTO - BL', 'GM43127BL44', 1, 4900, 7490],
            ['GAMBOL - GM43127CR - 40 - CHTO - CR', 'GM43127CR40', 1, 4900, 7490],
            ['GAMBOL - GM43127CR - 41 - CHTO - CR', 'GM43127CR41', 1, 4900, 7490],
            ['GAMBOL - GM43127CR - 42 - CHTO - CR', 'GM43127CR42', 2, 4900, 7490],
            ['GAMBOL - GM43127CR - 43 - CHTO - CR', 'GM43127CR43', 1, 4900, 7490],
            ['GAMBOL - GM43127CR - 44 - CHTO - CR', 'GM43127CR44', 1, 4900, 7490],
        ],
        'aeromax_kids_decks_inventory.json' => [
            ['AEROMAX - 4570-AT-25 - 32 - AGTO', '4570AT2532', 1, 3800, 4750],
            ['AEROMAX - 4570-AT-25 - 33 - AGTO', '4570AT2533', 1, 3800, 4750],
            ['AEROMAX - 4570-AT-25 - 34 - AGTO', '4570AT2534', 1, 3800, 4750],
            ['AEROMAX - 4570-AT-25 - 35 - AGTO', '4570AT2535', 1, 3800, 4750],
            ['AEROMAX - 4570-AT-25 - 36 - AGTO', '4570AT2536', 1, 3800, 4750],
            ['AEROMAX - 4570-AT-25 - 37 - AGTO', '4570AT2537', 1, 3800, 4750],
        ],
        'kids_boys_shoes_inventory.json' => [
            ['EXPERT-ULTRA-1-AATO-BW', 'ULTRA4BW1', 1, 3300, 4890],
            ['EXPERT-ULTRA-2-AATO-BW', 'ULTRA4BW2', 2, 3300, 4890],
            ['EXPERT-ULTRA-3-AATO-BW', 'ULTRA4BW3', 1, 3300, 4890],
            ['EXPERT-ULTRA-4-AATO-BW', 'ULTRA4BW4', 1, 3300, 4890],
            ['EXPERT-ULTRA-11-AATO-BW', 'ULTRA4BW11', 1, 3300, 4890],
            ['EXPERT-ULTRA-12-AATO-BW', 'ULTRA4BW12', 1, 3300, 4890],
            ['EXPERT-ULTRA-13-AATO-BW', 'ULTRA4BW13', 1, 3300, 4890],
            ['EVOK-ROCKSTAR5-1-CTKO-GR', 'ROCKSTAR5GR1', 1, 4050, 5490],
            ['EVOK-ROCKSTAR5-2-CTKO-GR', 'ROCKSTAR5GR2', 1, 4050, 5490],
            ['EVOK-ROCKSTAR5-3-CTKO-GR', 'ROCKSTAR5GR3', 1, 4050, 5490],
            ['EVOK-ROCKSTAR5-12-CTKO-GR', 'ROCKSTAR5GR12', 1, 4050, 5490],
            ['TEUZ-AONE01-1-AATO-GR', 'AONE01GR1', 1, 3300, 4890],
            ['TEUZ-AONE01-11-AATO-GR', 'AONE01GR11', 1, 3300, 4890],
            ['TEUZ-AONE01-12-AATO-GR', 'AONE01GR12', 1, 3300, 4890],
            ['TEUZ-AONE01-13-AATO-GR', 'AONE01GR13', 1, 3300, 4890],
            ['EVOK-ROCKSTAR5-1-AATO-BKG', 'ROCKSTAR5BKG1', 1, 3300, 4890],
            ['EVOK-ROCKSTAR5-2-AATO-BKG', 'ROCKSTAR5BKG2', 1, 3300, 4890],
            ['EVOK-ROCKSTAR5-3-AATO-BKG', 'ROCKSTAR5BKG3', 2, 3300, 4890],
            ['EVOK-ROCKSTAR5-5-AATO-BKG', 'ROCKSTAR5BKG5', 1, 3300, 4890],
            ['EVOK-ROCKSTAR5-11-AATO-BKG', 'ROCKSTAR5BKG11', 1, 3300, 4890],
            ['EVOK-ROCKSTAR5-12-AATO-BKG', 'ROCKSTAR5BKG12', 1, 3300, 4890],
            ['EVOK-ROCKSTAR5-13-AATO-BKG', 'ROCKSTAR5BKG13', 1, 3300, 4890],
            ['EXPERT-ULTRA-4-1-AATO', 'ULTRA41', 1, 3300, 4890],
            ['EXPERT-ULTRA-4-2-AATO', 'ULTRA42', 2, 3300, 4890],
            ['EXPERT-ULTRA-4-3-AATO', 'ULTRA43', 1, 3300, 4890],
            ['EXPERT-ULTRA-4-4-AATO', 'ULTRA44', 1, 3300, 4890],
            ['EXPERT-ULTRA-4-11-AATO', 'ULTRA411', 1, 3300, 4890],
            ['EXPERT-ULTRA-4-12-AATO', 'ULTRA412', 1, 3300, 4890],
            ['EXPERT-ULTRA-4-13-AATO', 'ULTRA413', 1, 3300, 4890],
            ['KIX-KS2002-1-ALTO-W', 'KS2002W1', 1, 3200, 4790],
            ['KIX-KS2002-2-ALTO-W', 'KS2002W2', 1, 3200, 4790],
            ['KIX-KS2002-3-ALTO-W', 'KS2002W3', 1, 3200, 4790],
            ['LIVEIT-ONDDOOR1-1-LHTO-BGB', 'ONDOOR1BGB1', 1, 2900, 4750],
            ['LIVEIT-ONDDOOR1-2-LHTO-BGB', 'ONDOOR1BGB2', 1, 2900, 4750],
            ['LIVEIT-ONDDOOR1-3-LHTO-BGB', 'ONDOOR1BGB3', 1, 2900, 4750],
            ['LIVEIT-ONDDOOR1-4-LHTO-BGB', 'ONDOOR1BGB4', 1, 2900, 4750],
            ['LIVEIT-ONDDOOR1-5-LHTO-BGB', 'ONDOOR1BGB5', 1, 2900, 4750],
            ['LIVEIT-ONDDOOR1-11-LHTO-BGB', 'ONDOOR1BGB11', 1, 2900, 4750],
            ['LIVEIT-ONDDOOR1-12-LHTO-BGB', 'ONDOOR1BGB12', 1, 2900, 4750],
            ['LIVEIT-ONDDOOR1-13-LHTO-BGB', 'ONDOOR1BGB13', 1, 2900, 4750],
        ],
        'kids_girls_shoes_inventory.json' => [
            ['EXPERT-ROXY6-1-ALTO-W', 'ROXY6W1', 1, 3200, 4950],
            ['EXPERT-ROXY6-2-ALTO-W', 'ROXY6W2', 1, 3200, 4950],
            ['EXPERT-ROXY6-3-ALTO-W', 'ROXY6W3', 1, 3200, 4950],
            ['EXPERT-ROXY6-11-ALTO-W', 'ROXY6W11', 1, 3200, 4950],
            ['EXPERT-ROXY6-12-ALTO-W', 'ROXY6W12', 1, 3200, 4950],
            ['EXPERT-ROXY6-13-ALTO-W', 'ROXY6W13', 1, 3200, 4950],
            ['EXPERT-LILY10-1-ALTO-C', 'LILY10C1', 1, 3200, 5490],
            ['EXPERT-LILY10-2-ALTO-C', 'LILY10C2', 1, 3200, 5490],
            ['EXPERT-LILY10-3-ALTO-C', 'LILY10C3', 1, 3200, 5490],
            ['EXPERT-LILY10-1-ALTO-PI', 'LILY10PI1', 1, 3200, 5490],
            ['EXPERT-LILY10-2-ALTO-PI', 'LILY10PI2', 1, 3200, 5490],
            ['EXPERT-LILY10-3-ALTO-PI', 'LILY10PI3', 1, 3200, 5490],
            ['KOVIES-TEENA-3-1-ALTO-PI', 'TEENA3PI1', 1, 3200, 4950],
            ['KOVIES-TEENA-3-2-ALTO-PI', 'TEENA3PI2', 1, 3200, 4950],
            ['KOVIES-TEENA-3-3-ALTO-PI', 'TEENA3PI3', 1, 3200, 4950],
            ['KOVIES-TEENA-3-11-ALTO-PI', 'TEENA3PI11', 1, 3200, 4950],
            ['KOVIES-TEENA-3-12-ALTO-PI', 'TEENA3PI12', 1, 3200, 4950],
            ['KOVIES-TEENA-3-13-ALTO-PI', 'TEENA3PI13', 1, 3200, 4950],
            ['EXPERT-CUTIE-5-3-CKTT-FW', 'CUTIE5FW3', 1, 4500, 5990],
            ['EXPERT-CUTIE-5-11-CKTT-FW', 'CUTIE5FW11', 1, 4500, 5990],
            ['EXPERT-CUTIE-5-12-CKTT-FW', 'CUTIE5FW12', 1, 4500, 5990],
            ['EXPERT-CUTIE-5-13-CKTT-FW', 'CUTIE5FW13', 1, 4500, 5990],
            ['KOVIES-TEENA-2-3-ALTO-W', 'TEENA2W3', 1, 3200, 5490],
            ['KOVIES-TEENA-2-11-ALTO-W', 'TEENA2W11', 1, 3200, 5490],
            ['KOVIES-TEENA-2-12-ALTO-W', 'TEENA2W12', 1, 3200, 5490],
            ['KOVIES-TEENA-2-13-ALTO-W', 'TEENA2W13', 1, 3200, 5490],
            ['KIX-KS2002-1-ALTO-W', 'KS2002W1', 1, 3200, 4790],
            ['KIX-KS2002-2-ALTO-W', 'KS2002W2', 1, 3200, 4790],
            ['KIX-KS2002-3-ALTO-W', 'KS2002W3', 1, 3200, 4790],
            ['LIVEIT-ONDDOOR1-1-LHTO-BGB', 'ONDOOR1BGB1', 1, 2900, 4750],
            ['LIVEIT-ONDDOOR1-2-LHTO-BGB', 'ONDOOR1BGB2', 1, 2900, 4750],
            ['LIVEIT-ONDDOOR1-3-LHTO-BGB', 'ONDOOR1BGB3', 1, 2900, 4750],
            ['LIVEIT-ONDDOOR1-4-LHTO-BGB', 'ONDOOR1BGB4', 1, 2900, 4750],
            ['LIVEIT-ONDDOOR1-5-LHTO-BGB', 'ONDOOR1BGB5', 1, 2900, 4750],
            ['LIVEIT-ONDDOOR1-11-LHTO-BGB', 'ONDOOR1BGB11', 1, 2900, 4750],
            ['LIVEIT-ONDDOOR1-12-LHTO-BGB', 'ONDOOR1BGB12', 1, 2900, 4750],
            ['LIVEIT-ONDDOOR1-13-LHTO-BGB', 'ONDOOR1BGB13', 1, 2900, 4750],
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
                    $previous = $allSkus[$sku] ?? null;
                    if ($source[0] !== 'kids_girls_shoes_inventory.json'
                        || $previous === null || $previous['source'] !== 'kids_boys_shoes_inventory.json'
                        || $previous['item']['barcode'] !== $barcode
                        || $previous['item']['item_name'] !== $item['item_name']
                        || $previous['item']['purchase_price'] !== $item['purchase_price']
                        || $previous['item']['selling_price'] !== $item['selling_price']) {
                        throw new RuntimeException("Conflicting SKU or barcode across supplied inventory files: {$sku} / {$barcode}.");
                    }
                } else {
                    $allSkus[$sku] = ['source' => $source[0], 'item' => $item];
                    $allBarcodes[$barcode] = $sku;
                }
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
                                // Eleven exact rows occur in both kids shoe files. Keep their first category.
                                $productSub = $sub;
                                if ($file === 'kids_girls_shoes_inventory.json'
                                    && isset($categories['KIDS>KIDS BOYS SHOES'])
                                    && (int) $product->sub_category_id === $categories['KIDS>KIDS BOYS SHOES']->id) {
                                    $productSub = $categories['KIDS>KIDS BOYS SHOES'];
                                }
                                if ($product->trashed() || ! $product->is_active || $product->name !== $sku
                                    || $product->barcode !== $barcode || (int) $product->main_category_id !== (int) $productSub->main_category_id
                                    || (int) $product->sub_category_id !== $productSub->id || (int) $product->base_unit_id !== $unit->id) {
                                    throw new RuntimeException("Existing product {$sku} does not match {$file}.");
                                }
                            } else {
                                if ($barcodeOwner !== null) {
                                    throw new RuntimeException("Barcode {$barcode} already belongs to another SHOE LALA product.");
                                }
                                $product = Product::query()->create([
                                    'name' => $sku,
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
        return strtoupper(preg_replace('/\s+/', '', trim($name)));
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

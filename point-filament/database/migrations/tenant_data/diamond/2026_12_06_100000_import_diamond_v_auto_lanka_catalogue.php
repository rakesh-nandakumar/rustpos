<?php

use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Catalog\ProductAttribute;
use App\Models\Catalog\SubCategory;
use App\Models\Central\Tenant;
use App\Models\Department;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Services\CurrentContext;
use App\Services\ProductBarcodes;
use App\Support\SortCodeGenerator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Diamond V Auto Lanka (PVT) LTD (tenant 16): the product catalogue from
 * their old system, and nothing else.
 *
 *  - Main categories: the four catalogues they buy from (GNJ, JMC, OE and
 *    PRIMAKE EXIM), under the General department, each with a supplier of
 *    the same name.
 *  - Sub categories, with their old sort codes where still free.
 *  - Products, with their old SKUs and barcodes (a product without one gets
 *    its SKU, as a new product does) and the colour as an attribute.
 *
 * Not brought over: stock, prices (a lot carries the selling price and cost
 * here, so they come with the first GRN), images (they were files on the old
 * website), the website catalogue, customers, sales, users and the rest. The
 * one inactive test product ("gdfddg") is left out.
 *
 * Products are matched by SKU, so a product that is already there is brought
 * in line rather than added twice; one deleted on purpose is left alone. That
 * includes the 76 PRIMAKE EXIM products the Mubarak invoice import
 * (2026_12_05_000001, which runs first) received with their stock under
 * General > Imported Auto Parts: they move to their catalogue's categories,
 * their stock untouched. Everything is written in one transaction.
 */
return new class extends Migration
{
    private const TENANT_ID = 16;

    private const TENANT_NAME = 'Diamond V Auto Lanka (PVT) LTD';

    private const TENANT_SLUG = 'diamond';

    private const DEPARTMENT = 'General';

    private const COLOR = 'Color';

    /** Sort code => [name, description]. */
    private const MAIN_CATEGORIES = [
        'GNJ' => ['GNJ', 'GNJ Auto Parts'],
        'JMC' => ['JMC', 'JMC Auto Parts'],
        'OE' => ['OE', 'OE Auto Parts'],
        'PRIMA' => ['PRIMAKE EXIM', null],
    ];

    /** [main category sort code, sort code, name]. */
    private const SUB_CATEGORIES = [
        ['GNJ', 'CFFC', 'COLD FORGED FLANGE CUP'],
        ['GNJ', 'SBS', 'SLIDER BLOCK SET'],
        ['GNJ', 'CH', 'CLUTCH HOUSING'],
        ['GNJ', 'WAB', 'WIPER (ARM+BLADE)'],
        ['GNJ', 'BRK-BCS04', 'BALL RACER KIT : B/CS-04'],
        ['GNJ', 'BRK-BCS06', 'BALL RACER KIT : B/CS-06'],
        ['GNJ', 'BRK-BCS03', 'BALL RACER KIT : B/CS-03'],
        ['GNJ', 'BRK-PCS01', 'BALL RACER KIT : P/CS-01'],
        ['GNJ', 'TA', 'TRAILING ARM'],
        ['GNJ', 'CRK', 'CONNECTING ROD KIT'],
        ['GNJ', 'RA', 'REAR AXLE'],
        ['GNJ', 'FA', 'FRONT AXLE'],
        ['GNJ', 'PP', 'PIVOT PIN'],
        ['GNJ', 'WH', 'WIRING HARNESS'],
        ['GNJ', 'HRN', 'HORN'],
        ['GNJ', 'WRM', 'WHEEL RIM'],
        ['GNJ', 'FH', 'FRONT HUB'],
        ['GNJ', 'BD', 'BRAKE DRUM'],
        ['GNJ', 'RH', 'REAR HUB'],
        ['GNJ', 'WC', 'WHEEL CYLINDER'],
        ['GNJ', 'WCK', 'WHEEL CYLINDER KIT'],
        ['GNJ', 'MCA', 'MASTER CYLINDER ASSY'],
        ['GNJ', 'MCK', 'MASTER CYLINDER KIT'],
        ['GNJ', 'OC', 'OIL CONTAINER'],
        ['GNJ', 'BB', 'BALL BEARING'],
        ['GNJ', 'NB4', 'NEEDLE BEARING (4ST)'],
        ['GNJ', 'NB2', 'NEEDLE BEARING (2ST)'],
        ['GNJ', 'CBK', 'CYLINDER BLOCK KIT'],
        ['GNJ', 'BSK', 'BRAKE SHOE KIT'],
        ['GNJ', 'MS', 'MAIN SHAFT'],
        ['GNJ', 'MSP', 'MAIN SPRINDELSHAFT'],
        ['GNJ', 'DR', 'DOLLAR RUBBER'],
        ['GNJ', 'DJR', 'DOLLAR JUMBO RUBBER'],
        ['GNJ', 'AB', 'AXLE BOOT'],
        ['GNJ', 'RTA', 'ROTOR ASSY'],
        ['GNJ', 'BDX', 'BENDIX'],
        ['GNJ', 'CP', 'COIL PLATE'],
        ['GNJ', 'SMA', 'STARTER MOTOR ASSY'],
        ['GNJ', 'ARM', 'ARMATURE'],
        ['GNJ', 'AF', 'AIR FILTER'],
        ['GNJ', 'OF', 'OIL FILTER'],
        ['GNJ', 'FLC', 'FL MODEL CABLES'],
        ['GNJ', 'R205', 'RE 205CC CABLES'],
        ['GNJ', 'R175', 'RE 175CC CABLES'],
        ['GNJ', '2SC', '2-STROKE CABLES'],
        ['GNJ', 'PMC', 'PIAGGIO MODEL CABLES'],
        ['GNJ', 'PAI', 'PIAGGIO APE INNER'],
        ['GNJ', 'B4SI', 'BAJAJ 4 STROKE INNER'],
        ['GNJ', 'SLC', 'SILENCER'],
        ['GNJ', 'FC', 'FLANGE CUP'],
        ['JMC', 'GEN', 'General'],
        ['OE', 'GEN', 'General'],
        ['PRIMA', 'APEBO', 'APE BODY PARTS'],
        ['PRIMA', 'BAJAJ', 'BAJAJ'],
        ['PRIMA', 'MAHIN', 'MAHINDRA ALFA'],
    ];

    /** [SKU, name, barcode, main category, sub category, colour]. */
    private const PRODUCTS = [
        ['GNJ-CFFC-001', 'COLD FORGED FLANGE CUP - COMPACT SMALL', null, 'GNJ', 'CFFC'],
        ['GNJ-CFFC-002', 'COLD FORGED FLANGE CUP - COMPACT MEDIUM', null, 'GNJ', 'CFFC'],
        ['GNJ-CFFC-003', 'COLD FORGED FLANGE CUP - COMPACT BIG', null, 'GNJ', 'CFFC'],
        ['GNJ-CFFC-004', 'COLD FORGED FLANGE CUP - 205CC SMALL', null, 'GNJ', 'CFFC'],
        ['GNJ-CFFC-005', 'COLD FORGED FLANGE CUP - 205CC MEDIUM', null, 'GNJ', 'CFFC'],
        ['GNJ-SBS-001', 'SLIDER BLOCK SET - 16 CUT [WITH WASHER]', null, 'GNJ', 'SBS'],
        ['GNJ-CH-001', 'CLUTCH HOUSING - BAJAJ COMPACT', null, 'GNJ', 'CH'],
        ['GNJ-WAB-001', 'WIPER (ARM+BLADE) - BAJAJ COMPACT', null, 'GNJ', 'WAB'],
        ['GNJ-WAB-002', 'WIPER (ARM+BLADE) - BAJAJ 2 STROKE', null, 'GNJ', 'WAB'],
        ['GNJ-BRK-BCS04-001', 'BALL RACER KIT : B/CS-04 - OPTIMA, MAXIMA --', null, 'GNJ', 'BRK-BCS04'],
        ['GNJ-BRK-BCS06-001', 'BALL RACER KIT : B/CS-06 - OPTIMA, MAXIMA [BS6] --', null, 'GNJ', 'BRK-BCS06'],
        ['GNJ-BRK-BCS03-001', 'BALL RACER KIT : B/CS-03 - RE OLD', null, 'GNJ', 'BRK-BCS03'],
        ['GNJ-BRK-PCS01-001', 'BALL RACER KIT : P/CS-01 - APE', null, 'GNJ', 'BRK-PCS01'],
        ['GNJ-TA-001', 'TRAILING ARM - BAJAJ LEFT', null, 'GNJ', 'TA'],
        ['GNJ-TA-002', 'TRAILING ARM - BAJAJ RIGHT', null, 'GNJ', 'TA'],
        ['GNJ-CRK-001', 'CONNECTING ROD KIT - RE 205CC/ RE 175 CC', null, 'GNJ', 'CRK'],
        ['GNJ-CRK-002', 'CONNECTING ROD KIT - RE 5-PORT/RE 2-STROKE', null, 'GNJ', 'CRK'],
        ['GNJ-CRK-003', 'CONNECTING ROD KIT - COMPACT 4 - STROKE', null, 'GNJ', 'CRK'],
        ['GNJ-CRK-004', 'CONNECTING ROD KIT - PIAGGIO APE', null, 'GNJ', 'CRK'],
        ['GNJ-RA-001', 'REAR AXLE - BAJAJ ( K- MODEL)', null, 'GNJ', 'RA'],
        ['GNJ-RA-002', 'REAR AXLE - BAJAJ ( 3520 - BLACK)', null, 'GNJ', 'RA'],
        ['GNJ-FA-001', 'FRONT AXLE - BAJAJ BLACK', null, 'GNJ', 'FA'],
        ['GNJ-RA-003', 'REAR AXLE - PIAGGIO APE BLACK', null, 'GNJ', 'RA'],
        ['GNJ-FA-002', 'FRONT AXLE - PIAGGIO APE', null, 'GNJ', 'FA'],
        ['GNJ-PP-001', 'PIVOT PIN - COMPACT ( SIZE : STD)', null, 'GNJ', 'PP'],
        ['GNJ-PP-002', 'PIVOT PIN - COMPACT ( SIZE : 1)', null, 'GNJ', 'PP'],
        ['GNJ-PP-003', 'PIVOT PIN - 2 - STROKE (SIZE : STD)', null, 'GNJ', 'PP'],
        ['GNJ-PP-004', 'PIVOT PIN - 2 - STROKE (SIZE : 1)', null, 'GNJ', 'PP'],
        ['GNJ-PP-005', 'PIVOT PIN - APE ( SIZE : STD )', null, 'GNJ', 'PP'],
        ['GNJ-WH-001', 'WIRING HARNESS - AA201275', null, 'GNJ', 'WH'],
        ['GNJ-WH-002', 'WIRING HARNESS - AA201242', null, 'GNJ', 'WH'],
        ['GNJ-WH-003', 'WIRING HARNESS - AA201250', null, 'GNJ', 'WH'],
        ['GNJ-WH-004', 'WIRING HARNESS - AA201236', null, 'GNJ', 'WH'],
        ['GNJ-WH-005', 'WIRING HARNESS - AA201235', null, 'GNJ', 'WH'],
        ['GNJ-WH-006', 'WIRING HARNESS - 2 - STROKE FRONT (9 - PIN COUPLER 108)', null, 'GNJ', 'WH'],
        ['GNJ-WH-007', 'WIRING HARNESS - 2 - STROKE REAR (9 - PIN COUPLER 109)', null, 'GNJ', 'WH'],
        ['GNJ-HRN-001', 'HORN - 12V KING BS6 ( 6 BOLT)', null, 'GNJ', 'HRN'],
        ['GNJ-WRM-001', 'WHEEL RIM - BAJAJ 8 BOLT', null, 'GNJ', 'WRM'],
        ['GNJ-FH-001', 'FRONT HUB - BAJAJ 205CC/225CC (OPEN HALL)', null, 'GNJ', 'FH'],
        ['GNJ-FH-002', 'FRONT HUB - BAJAJ COMPACT 4S (CLOSE HALL)', null, 'GNJ', 'FH'],
        ['GNJ-FH-003', 'FRONT HUB - 2-STROKE', null, 'GNJ', 'FH'],
        ['GNJ-FH-004', 'FRONT HUB - PIAGGIO APE', null, 'GNJ', 'FH'],
        ['GNJ-BD-001', 'BRAKE DRUM - BAJAJ RE', null, 'GNJ', 'BD'],
        ['GNJ-BD-002', 'BRAKE DRUM - PIAGGIO APE', null, 'GNJ', 'BD'],
        ['GNJ-RH-001', 'REAR HUB - PIAGGIO APE', null, 'GNJ', 'RH'],
        ['GNJ-WC-001', 'WHEEL CYLINDER - BAJAJ 4-STROKE FRONT', null, 'GNJ', 'WC'],
        ['GNJ-WC-002', 'WHEEL CYLINDER - BAJAJ 4-STROKE REAR', null, 'GNJ', 'WC'],
        ['GNJ-WC-003', 'WHEEL CYLINDER - PIAGGIO APE FRONT', null, 'GNJ', 'WC'],
        ['GNJ-WC-004', 'WHEEL CYLINDER - PIAGGIO APE REAR', null, 'GNJ', 'WC'],
        ['GNJ-WCK-001', 'WHEEL CYLINDER KIT - COMPACT FRONT', null, 'GNJ', 'WCK'],
        ['GNJ-WCK-002', 'WHEEL CYLINDER KIT - COMPACT REAR', null, 'GNJ', 'WCK'],
        ['GNJ-WCK-003', 'WHEEL CYLINDER KIT - PIAGGIO APE FRONT', null, 'GNJ', 'WCK'],
        ['GNJ-WCK-004', 'WHEEL CYLINDER KIT - PIAGGIO APE REAR', null, 'GNJ', 'WCK'],
        ['GNJ-MCA-001', 'MASTER CYLINDER ASSY - BAJAJ 3 WHEELER N/M', null, 'GNJ', 'MCA'],
        ['GNJ-MCA-002', 'MASTER CYLINDER ASSY - BAJAJ COMPACT/TV', null, 'GNJ', 'MCA'],
        ['GNJ-MCA-003', 'MASTER CYLINDER ASSY - APE DIESEL BS4', null, 'GNJ', 'MCA'],
        ['GNJ-MCK-001', 'MASTER CYLINDER KIT - APE DIESEL BS4', null, 'GNJ', 'MCK'],
        ['GNJ-OC-001', 'OIL CONTAINER - BAJAJ COMPACT BS4', null, 'GNJ', 'OC'],
        ['GNJ-OC-002', 'OIL CONTAINER - BAJAJ COMPACT BS6', null, 'GNJ', 'OC'],
        ['GNJ-BB-001', 'BALL BEARING - 6006.2RS', null, 'GNJ', 'BB'],
        ['GNJ-BB-002', 'BALL BEARING - 6004.2RS', null, 'GNJ', 'BB'],
        ['GNJ-BB-003', 'BALL BEARING - 6301.2RS', null, 'GNJ', 'BB'],
        ['GNJ-BB-004', 'BALL BEARING - 6302.2RS', null, 'GNJ', 'BB'],
        ['GNJ-BB-005', 'BALL BEARING - 6201.2RS', null, 'GNJ', 'BB'],
        ['GNJ-BB-006', 'BALL BEARING - 6202.2RS', null, 'GNJ', 'BB'],
        ['GNJ-BB-007', 'BALL BEARING - 6203.2RS', null, 'GNJ', 'BB'],
        ['GNJ-BB-008', 'BALL BEARING - 6205.2RS', null, 'GNJ', 'BB'],
        ['GNJ-BB-009', 'BALL BEARING - 6005.2RS', null, 'GNJ', 'BB'],
        ['GNJ-BB-010', 'BALL BEARING - 6204.ZZ', null, 'GNJ', 'BB'],
        ['GNJ-BB-011', 'BALL BEARING - 6305.2RS', null, 'GNJ', 'BB'],
        ['GNJ-BB-012', 'BALL BEARING - 6906.2RS', null, 'GNJ', 'BB'],
        ['GNJ-BB-013', 'BALL BEARING - 6300.2RS', null, 'GNJ', 'BB'],
        ['GNJ-BB-014', 'BALL BEARING - 6905.2RS', null, 'GNJ', 'BB'],
        ['GNJ-BB-015', 'BALL BEARING - 63/28 PLAIN', null, 'GNJ', 'BB'],
        ['GNJ-NB4-001', 'NEEDLE BEARING (4ST) - SL3520', null, 'GNJ', 'NB4'],
        ['GNJ-NB2-001', 'NEEDLE BEARING (2ST) - DL3520', null, 'GNJ', 'NB2'],
        ['GNJ-CBK-001', 'CYLINDER BLOCK KIT - COMPACT 4STROKE', null, 'GNJ', 'CBK'],
        ['GNJ-CBK-002', 'CYLINDER BLOCK KIT - BAJAJ RE 205', null, 'GNJ', 'CBK'],
        ['GNJ-CBK-003', 'CYLINDER BLOCK KIT - BAJAJ RE 5-PORT', null, 'GNJ', 'CBK'],
        ['GNJ-CBK-004', 'CYLINDER BLOCK KIT - PIAGGIO BS2', null, 'GNJ', 'CBK'],
        ['GNJ-CBK-005', 'CYLINDER BLOCK KIT - PIAGGIO BS3', null, 'GNJ', 'CBK'],
        ['GNJ-CBK-006', 'CYLINDER BLOCK KIT - PIAGGIO BS4', null, 'GNJ', 'CBK'],
        ['GNJ-BSK-001', 'BRAKE SHOE KIT - BAJAJ', null, 'GNJ', 'BSK'],
        ['GNJ-BSK-002', 'BRAKE SHOE KIT - PIAGGIO FRONT', null, 'GNJ', 'BSK'],
        ['GNJ-BSK-003', 'BRAKE SHOE KIT - PIAGGIO REAR LEFT', null, 'GNJ', 'BSK'],
        ['GNJ-BSK-004', 'BRAKE SHOE KIT - PIAGGIO REAR RIGHT', null, 'GNJ', 'BSK'],
        ['GNJ-MS-001', 'MAIN SHAFT - BAJAJ 2-STROKE', null, 'GNJ', 'MS'],
        ['GNJ-MSP-001', 'MAIN SPRINDELSHAFT - BAJAJ 2 STROKE', null, 'GNJ', 'MSP'],
        ['GNJ-DR-001', 'DOLLAR RUBBER - COMPACT BLUE', null, 'GNJ', 'DR'],
        ['GNJ-DJR-001', 'DOLLAR JUMBO RUBBER - PLAIN GREEN', null, 'GNJ', 'DJR'],
        ['GNJ-AB-001', 'AXLE BOOT - BAJAJ 4ST SMALL', null, 'GNJ', 'AB'],
        ['GNJ-AB-002', 'AXLE BOOT - BAJAJ 4ST BIG', null, 'GNJ', 'AB'],
        ['GNJ-RTA-001', 'ROTOR ASSY - ROTAR ASSY BS4 AA51', null, 'GNJ', 'RTA'],
        ['GNJ-RTA-002', 'ROTOR ASSY - ROTAR ASSY -BS3 AN09', null, 'GNJ', 'RTA'],
        ['GNJ-BDX-001', 'BENDIX - BAJAJ FULL BENDIX', null, 'GNJ', 'BDX'],
        ['GNJ-BDX-002', 'BENDIX - BAJAJ HALF BENDIX', null, 'GNJ', 'BDX'],
        ['GNJ-CP-001', 'COIL PLATE - BAJAJ 2ST G2498', null, 'GNJ', 'CP'],
        ['GNJ-CP-002', 'COIL PLATE - COMPACT BS4 GAN13', null, 'GNJ', 'CP'],
        ['GNJ-CP-003', 'COIL PLATE - COMPACT BS6 GAA94', null, 'GNJ', 'CP'],
        ['GNJ-CP-004', 'COIL PLATE - 205 GAZ02', null, 'GNJ', 'CP'],
        ['GNJ-CP-005', 'COIL PLATE - 175 GAA51', null, 'GNJ', 'CP'],
        ['GNJ-SMA-001', 'STARTER MOTOR ASSY - GAF21( 2H)', null, 'GNJ', 'SMA'],
        ['GNJ-SMA-002', 'STARTER MOTOR ASSY - AA92(3H)', null, 'GNJ', 'SMA'],
        ['GNJ-ARM-001', 'ARMATURE - GAA82', null, 'GNJ', 'ARM'],
        ['GNJ-AF-001', 'AIR FILTER - COMPACT GBJ62', null, 'GNJ', 'AF'],
        ['GNJ-AF-002', 'AIR FILTER - 205 GB483', null, 'GNJ', 'AF'],
        ['GNJ-AF-003', 'AIR FILTER - CNG G0331', null, 'GNJ', 'AF'],
        ['GNJ-OF-001', 'OIL FILTER - CNG G0330', null, 'GNJ', 'OF'],
        ['GNJ-OF-002', 'OIL FILTER - COMPACT GBJ90', null, 'GNJ', 'OF'],
        ['GNJ-FLC-001', 'FL MODEL CABLES - REVERSE CABLE AZ161212', null, 'GNJ', 'FLC'],
        ['GNJ-FLC-002', 'FL MODEL CABLES - HAND BRAKE CABLE FRONT 24151058', null, 'GNJ', 'FLC'],
        ['GNJ-FLC-003', 'FL MODEL CABLES - HAND BRAKE CABLE REAR LH 24151059', null, 'GNJ', 'FLC'],
        ['GNJ-FLC-004', 'FL MODEL CABLES - HAND BRAKE CABLE REAR RH 24151060', null, 'GNJ', 'FLC'],
        ['GNJ-FLC-005', 'FL MODEL CABLES - CHOKE CABLE 24191182', null, 'GNJ', 'FLC'],
        ['GNJ-FLC-006', 'FL MODEL CABLES - FUEL COCK CABLE GREY 24191136', null, 'GNJ', 'FLC'],
        ['GNJ-FLC-007', 'FL MODEL CABLES - FUEL COCK CABLE BLACK 24191137', null, 'GNJ', 'FLC'],
        ['GNJ-FLC-008', 'FL MODEL CABLES - SPEEDOMETER CABLE AA191102', null, 'GNJ', 'FLC'],
        ['GNJ-FLC-009', 'FL MODEL CABLES - CLUTCH CABLE AA191092', null, 'GNJ', 'FLC'],
        ['GNJ-FLC-010', 'FL MODEL CABLES - GEAR CABLE BLACK AA191093', null, 'GNJ', 'FLC'],
        ['GNJ-FLC-011', 'FL MODEL CABLES - GEAR CABLE WHITE AA191094', null, 'GNJ', 'FLC'],
        ['GNJ-FLC-012', 'FL MODEL CABLES - ACCELERATOR CABLE AA191091', null, 'GNJ', 'FLC'],
        ['GNJ-R205-001', 'RE 205CC CABLES - REVERSE CABLE AA191068', null, 'GNJ', 'R205'],
        ['GNJ-R205-002', 'RE 205CC CABLES - ACCELERATOR CABLE 24191059', null, 'GNJ', 'R205'],
        ['GNJ-R205-003', 'RE 205CC CABLES - CHOKE CABLE AF191007', null, 'GNJ', 'R205'],
        ['GNJ-R205-004', 'RE 205CC CABLES - ACCELERATOR CABLE AA191073', null, 'GNJ', 'R205'],
        ['GNJ-R205-005', 'RE 205CC CABLES - SPEEDOMETER CABLE AA191071', null, 'GNJ', 'R205'],
        ['GNJ-R205-006', 'RE 205CC CABLES - CLUTCH CABLE AA191064', null, 'GNJ', 'R205'],
        ['GNJ-R205-007', 'RE 205CC CABLES - CLUTCH CABLE AA191077', null, 'GNJ', 'R205'],
        ['GNJ-R205-008', 'RE 205CC CABLES - GEAR CABLE WHITE BA191051', null, 'GNJ', 'R205'],
        ['GNJ-R205-009', 'RE 205CC CABLES - GEAR CABLE BLACK AA191052', null, 'GNJ', 'R205'],
        ['GNJ-R175-001', 'RE 175CC CABLES - ACCELERATOR CABLE AA191065', null, 'GNJ', 'R175'],
        ['GNJ-2SC-001', '2-STROKE CABLES - CHOKE CABLE 24191086', null, 'GNJ', '2SC'],
        ['GNJ-PMC-001', 'PIAGGIO MODEL CABLES - MPRESSION TRANSMISSION ASSY FOR ST B0', null, 'GNJ', 'PMC'],
        ['GNJ-PMC-002', 'PIAGGIO MODEL CABLES - SOLINE CONTROL TRANSMISSION ASSY 5876', null, 'GNJ', 'PMC'],
        ['GNJ-PMC-003', 'PIAGGIO MODEL CABLES - ABLE GEAR CONTROL ASSY DARK GREY 5876', null, 'GNJ', 'PMC'],
        ['GNJ-PMC-004', 'PIAGGIO MODEL CABLES - SPEEDOMETER CABLE 645124', null, 'GNJ', 'PMC'],
        ['GNJ-PMC-005', 'PIAGGIO MODEL CABLES - LUTCH CONTROL TRANSMISSION ASSY 6047', null, 'GNJ', 'PMC'],
        ['GNJ-PMC-006', 'PIAGGIO MODEL CABLES - CHOKE CABLE OLD MODEL APE 632167', null, 'GNJ', 'PMC'],
        ['GNJ-PMC-007', 'PIAGGIO MODEL CABLES - HAND BRAKE CABLE 567719', null, 'GNJ', 'PMC'],
        ['GNJ-PAI-001', 'PIAGGIO APE INNER - CLUTCH', null, 'GNJ', 'PAI'],
        ['GNJ-PAI-002', 'PIAGGIO APE INNER - GEAR', null, 'GNJ', 'PAI'],
        ['GNJ-PAI-003', 'PIAGGIO APE INNER - ACC', null, 'GNJ', 'PAI'],
        ['GNJ-PAI-004', 'PIAGGIO APE INNER - REVERSE', null, 'GNJ', 'PAI'],
        ['GNJ-PAI-005', 'PIAGGIO APE INNER - STOP', null, 'GNJ', 'PAI'],
        ['GNJ-PAI-006', 'PIAGGIO APE INNER - DC', null, 'GNJ', 'PAI'],
        ['GNJ-B4SI-001', 'BAJAJ 4 STROKE INNER - CLUTCH NORMAL', null, 'GNJ', 'B4SI'],
        ['GNJ-B4SI-002', 'BAJAJ 4 STROKE INNER - GEAR NORMAL', null, 'GNJ', 'B4SI'],
        ['GNJ-FA-003', 'FRONT AXLE - COMPACT WHITE', null, 'GNJ', 'FA'],
        ['GNJ-CBK-007', 'CYLINDER BLOCK KIT - 175CC', null, 'GNJ', 'CBK'],
        ['GNJ-SLC-001', 'SILENCER - BS 6', null, 'GNJ', 'SLC'],
        ['GNJ-PP-006', 'PIVOT PIN - COMPACT SIZE 5', null, 'GNJ', 'PP'],
        ['GNJ-PP-007', 'PIVOT PIN - COMPACT SIZE 6', null, 'GNJ', 'PP'],
        ['GNJ-FC-001', 'FLANGE CUP - TVS KING SMALL', null, 'GNJ', 'FC'],
        ['GNJ-FC-002', 'FLANGE CUP - TVS KING BIG', null, 'GNJ', 'FC'],
        ['GNJ-OF-003', 'OIL FILTER - TVS KING', null, 'GNJ', 'OF'],
        ['JMC-GEN-001', 'LE BEARING KIT', null, 'JMC', 'GEN'],
        ['JMC-GEN-002', 'GEAR SHIFTER', null, 'JMC', 'GEN'],
        ['JMC-GEN-003', 'GOVERNOR SUPPORTER BS 2', null, 'JMC', 'GEN'],
        ['JMC-GEN-004', 'CONNECTING ROD BS 2', null, 'JMC', 'GEN'],
        ['JMC-GEN-005', 'HUB PIN SET', null, 'JMC', 'GEN'],
        ['JMC-GEN-006', 'CROSS AND BOLT KIT', null, 'JMC', 'GEN'],
        ['JMC-GEN-007', 'FEED PUMP OE POP', null, 'JMC', 'GEN'],
        ['JMC-GEN-008', 'OIL PUMP POP', null, 'JMC', 'GEN'],
        ['JMC-GEN-009', '1ST GEAR', null, 'JMC', 'GEN'],
        ['JMC-GEN-010', '2ND GEAR', null, 'JMC', 'GEN'],
        ['JMC-GEN-011', '3RD GEAR', null, 'JMC', 'GEN'],
        ['JMC-GEN-012', '4TH GEAR', null, 'JMC', 'GEN'],
        ['JMC-GEN-013', 'CAM FOLLOWER KIT', null, 'JMC', 'GEN'],
        ['JMC-GEN-014', 'MAIN HOUSING 11 HOLE NM ORI', null, 'JMC', 'GEN'],
        ['JMC-GEN-015', 'ENGINE SIDE COVER NM OE QUALITY', null, 'JMC', 'GEN'],
        ['JMC-GEN-016', 'GEAR BOX COVER', null, 'JMC', 'GEN'],
        ['JMC-GEN-017', 'BORE PISTON KIT BS 3', null, 'JMC', 'GEN'],
        ['JMC-GEN-018', 'CRANKSHAFT BS-2', null, 'JMC', 'GEN'],
        ['JMC-GEN-019', 'CRANKSHAFT BS-3', null, 'JMC', 'GEN'],
        ['JMC-GEN-020', 'BORE PISTON KIT BS 2', null, 'JMC', 'GEN'],
        ['JMC-GEN-021', 'CAMSHAFT BS 2', null, 'JMC', 'GEN'],
        ['JMC-GEN-022', 'SUPPORT PLATE BS 2', null, 'JMC', 'GEN'],
        ['JMC-GEN-023', 'CYLINDER HEAD BS 3', null, 'JMC', 'GEN'],
        ['JMC-GEN-024', 'CLUSTER GEAR APE', null, 'JMC', 'GEN'],
        ['JMC-GEN-025', 'CLUSTER GEAR ALFA', null, 'JMC', 'GEN'],
        ['JMC-GEN-026', 'WHEEL CYLINDER ASSY POP PACK F', null, 'JMC', 'GEN'],
        ['JMC-GEN-027', 'WHEEL CYLINDER ASSY POP PACK R', null, 'JMC', 'GEN'],
        ['JMC-GEN-028', 'FULL CUP CONESET', null, 'JMC', 'GEN'],
        ['JMC-GEN-029', 'CRANKSHAFT BS 2 FULL KIT', null, 'JMC', 'GEN'],
        ['JMC-GEN-030', 'ROCKER ARM KIT WITH ORI BOLT BS 2', null, 'JMC', 'GEN'],
        ['JMC-GEN-031', 'SET OF MAIN BUSH', null, 'JMC', 'GEN'],
        ['JMC-GEN-032', 'ORI RUBBER SLEEVE RED', null, 'JMC', 'GEN'],
        ['JMC-GEN-033', 'ORI RUBBER SLEEVE BLACK', null, 'JMC', 'GEN'],
        ['JMC-GEN-034', 'ORI RING SET BS 2', null, 'JMC', 'GEN'],
        ['JMC-GEN-035', 'MAGNET COIL 12 POLE', null, 'JMC', 'GEN'],
        ['JMC-GEN-036', 'MAGNET COIL 18 POLE', null, 'JMC', 'GEN'],
        ['JMC-GEN-037', 'FLEXIBLE CUPLING', null, 'JMC', 'GEN'],
        ['JMC-GEN-038', 'DUMPER ENGINE MOUNTING', null, 'JMC', 'GEN'],
        ['JMC-GEN-039', 'AXLE BOOT', null, 'JMC', 'GEN'],
        ['JMC-GEN-040', 'CLUTCH COMPLETE APE', null, 'JMC', 'GEN'],
        ['JMC-GEN-041', 'COMPLETE GEAR BOX', null, 'JMC', 'GEN'],
        ['JMC-GEN-042', 'CLUTCH PLATE ORI', null, 'JMC', 'GEN'],
        ['JMC-GEN-043', 'PRESSURE PLATE', null, 'JMC', 'GEN'],
        ['JMC-GEN-044', 'DIESEL FILTER', null, 'JMC', 'GEN'],
        ['JMC-GEN-045', 'OIL FILTER ORI', null, 'JMC', 'GEN'],
        ['JMC-GEN-046', 'REAR AXLE', null, 'JMC', 'GEN'],
        ['JMC-GEN-047', 'APE BRAKE DRUM', null, 'JMC', 'GEN'],
        ['JMC-GEN-048', 'CLUTCH BOX', null, 'JMC', 'GEN'],
        ['JMC-GEN-049', 'MC KIT', null, 'JMC', 'GEN'],
        ['JMC-GEN-050', 'RING GEAR ORI', null, 'JMC', 'GEN'],
        ['JMC-GEN-051', 'BORE PISTON KIT BS 4', null, 'JMC', 'GEN'],
        ['JMC-GEN-052', 'GOVERNER SUPPORTER BS 3', null, 'JMC', 'GEN'],
        ['JMC-GEN-053', 'GOVERNER SUPPORTER BS 4', null, 'JMC', 'GEN'],
        ['JMC-GEN-054', 'SUPPORT PLATE BS 4', null, 'JMC', 'GEN'],
        ['JMC-GEN-055', 'CONNECTING ROD BS 3', null, 'JMC', 'GEN'],
        ['JMC-GEN-056', 'CONNECTING ROD BS 4', null, 'JMC', 'GEN'],
        ['JMC-GEN-057', 'CABLE GEAR CONTROL(DARK GREY)', null, 'JMC', 'GEN'],
        ['JMC-GEN-058', 'GASOLINE CONTROL TRANSM ASSY', null, 'JMC', 'GEN'],
        ['JMC-GEN-059', 'CLUTCH CONTROL TRANSM ASSY', null, 'JMC', 'GEN'],
        ['JMC-GEN-060', 'SPEEDO CABLE-VE', null, 'JMC', 'GEN'],
        ['JMC-GEN-061', 'CABLE REVERSE GEAR CONTROL ASSY', null, 'JMC', 'GEN'],
        ['JMC-GEN-062', 'ENGINE STOP CONTROL TRANSM ASSY', null, 'JMC', 'GEN'],
        ['JMC-GEN-063', 'CABLE GEAR CONTROL ASSY NO 2(L.G)', null, 'JMC', 'GEN'],
        ['JMC-GEN-064', 'L BEND PIPE FILTER O PUMP PIPE', null, 'JMC', 'GEN'],
        ['JMC-GEN-065', '17X19 SMALL PIPE TO FILTER PIPE', null, 'JMC', 'GEN'],
        ['JMC-GEN-066', 'OVER FLOW PIPE/RETURN PIPE PASSENGER', null, 'JMC', 'GEN'],
        ['JMC-GEN-067', 'TANK TO PUMP MAIN PIPE PASSENGER', null, 'JMC', 'GEN'],
        ['JMC-GEN-068', 'BP KIT BS 2 BORE WITH BS PISTON', null, 'JMC', 'GEN'],
        ['JMC-GEN-069', 'NEEDLE BEARING 188', null, 'JMC', 'GEN'],
        ['JMC-GEN-070', 'NEEDLE BEARING 222812', null, 'JMC', 'GEN'],
        ['JMC-GEN-071', 'NEEDLE BEARING 222816', null, 'JMC', 'GEN'],
        ['JMC-GEN-072', 'NEEDLE BEARING SL3520', null, 'JMC', 'GEN'],
        ['JMC-GEN-073', 'NEEDLE BEARING 2520', null, 'JMC', 'GEN'],
        ['JMC-GEN-074', 'NEEDLE BEARING 2820', null, 'JMC', 'GEN'],
        ['JMC-GEN-075', 'DIFFERENTIAL CAGE BEARING 16010', null, 'JMC', 'GEN'],
        ['OE-GEN-001', 'ASSY BRAKE PEDAL WITH PAD FL', '24151256', 'OE', 'GEN'],
        ['OE-GEN-002', 'SWITCH REV LIGHT 4S P', 'BA201033', 'OE', 'GEN'],
        ['OE-GEN-003', 'CARBURETTOR ASSY', 'AA121199', 'OE', 'GEN'],
        ['OE-GEN-004', 'AXLE FRONT FE 4S', 'AB171034', 'OE', 'GEN'],
        ['OE-GEN-005', 'CROSS', 'AB101067', 'OE', 'GEN'],
        ['OE-GEN-006', 'ROCKER ARM ASSY', 'DK101755', 'OE', 'GEN'],
        ['OE-GEN-007', 'SEAT VALVE SPRING', 'AN101429', 'OE', 'GEN'],
        ['OE-GEN-008', 'GUIDECHAIN TENSIONER SIDE', 'AN101257', 'OE', 'GEN'],
        ['OE-GEN-009', 'KIT VALVE KIT 4ST RL', '36AA4102', 'OE', 'GEN'],
        ['OE-GEN-010', 'KIT VALVE KIT 4ST FL', '36AA4033', 'OE', 'GEN'],
        ['OE-GEN-011', 'CYLINDER BLOCK ASSY-205CC', 'AN101123', 'OE', 'GEN'],
        ['OE-GEN-012', 'KIT OIL SEAL COMPACT 2ST', '36241010', 'OE', 'GEN'],
        ['OE-GEN-013', 'KIT OIL SEAL COMPACT 2ST', '36244050', 'OE', 'GEN'],
        ['OE-GEN-014', 'OIL SEAL', '39191719', 'OE', 'GEN'],
        ['OE-GEN-015', 'CROSS', '35101059', 'OE', 'GEN'],
        ['PRIMA-BAJAJ-001', 'BODY ASSEMBLY BS4 AB01', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-002', 'GLASS FRAME RE OLD MODEL WITH BRACKET AB83', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-003', 'GLASS FRAME COMPACT WITH BRACKET AB82', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-004', 'DERA RE 2-STROKE AB04', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-005', 'DERA RE ASSEMBLY 205CC AB73', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-006', 'DERA COMPACT 4 STROKE AB07', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-007', 'Y BAR AB08', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-008', 'Y PLATE (SET OF 3)- 16G AB37', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-009', 'Y PATCH AB75', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-010', 'NECK AB09', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-011', 'FRONT FLOOR OLD MODEL AB10', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-012', 'FRONT FLOOR OLD MODEL+PLATE AB11', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-013', 'FRONT FLOOR NEW MODEL AB12', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-014', 'FRONT FLOOR NEW MODEL+PLATE AB13', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-015', 'REAR FLOOR OLD MODEL AB16', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-016', 'REAR FLOOR NEW MODEL AB79', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-017', 'FRONT FLOOR COMPACT AB14', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-018', 'FRONT FLOOR COMPACT+PLATE AB15', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-019', 'DRIVER PARTITION AB40', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-020', 'REAR DOOR OLD MODEL AB20', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-021', 'REAR DOOR COMPACT AB21', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-022', 'REAR GOLA OLD MODEL (SET) AB23', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-023', 'REAR GOLA COMPACT (SET) AB24', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-024', 'FRONT MUDGUARD AB18', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-025', 'SIDE MUDGUARD 4 ST BLUE (SET) AB19', null, 'PRIMA', 'BAJAJ', 'Blue'],
        ['PRIMA-BAJAJ-026', 'DASHBOARD OLD MODEL AB25', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-027', 'DASHBOARD NEW MODEL AB26', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-028', 'KICKBOX NEW MODEL PCS AB77', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-029', 'ENGINE CROSS AB38', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-030', 'PETROL DOOR AB72', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-031', 'DERA ANGLE AB62', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-032', 'DERA PATCH AB76', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-033', 'HOCKEY AB59', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-034', 'HOCKEY WITH DICKEY PANEL AB60', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-035', 'DASHBOARD DOOR AB70', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-036', 'PADKHA PATCH BS4 (SET) AB51', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-037', 'FULL STAR BS4 (SET) AB49', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-038', 'FULL STAR BS6 (SET) AB51', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-039', 'HALF STAR BS6 (SET) AB53', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-040', 'DERA SIDE SUPPORT (SET) AB61', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-041', 'BODY CHANNEL (16 GUAGE) PCS AB58', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-042', 'STAR INNER PILLAR PCS AB56', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-043', 'DICKEY PANEL LOWER BS4 AB46', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-044', 'REAR BUMPER OLD MODEL AB34', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-045', 'REAR BUMPER COMPACT AB35', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-046', 'FLOORING CORNER SAMOSA (SET) AB57', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-047', 'FRONT FLOOR DOWN SUPPORT AB54', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-048', 'HOOD PIPE (S/O/4) AB41', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-049', 'U-PIPE AB42', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-050', 'H PIPE AB43', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-051', 'REAR BUMPER BS6 AB48', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-052', 'REAR GOLA BS6 (SET) AB69', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-053', 'REAR FLOOR BS6 AB78', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-054', 'REAR DOOR BS6 AB22', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-055', 'DERA FULL SET OLD MODEL AB28', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-056', 'DERA FULL SET COMPACT AB29', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-057', 'FULL BODY BS6 AB31', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-APEBO-001', 'GLASS FRAME PASSANGER AP02', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-002', 'GLASS FRAME LOADING AP03', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-003', 'DERA AP04', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-004', 'FRONT FLOOR AP05', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-005', 'CENTER FLOOR AP06', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-006', 'TOP AP07', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-007', 'CABIN DOOR RIGHT AP08', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-008', 'CABIN DOOR LEFT AP09', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-009', 'ENGINE BONNET AP10', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-010', 'SIDE PANEL PASSANGER (SET) AP12', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-011', 'FOOTSTEP RIGHT AP14', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-012', 'FOOTSTEP LEFT AP15', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-013', 'DERA SUPPORT (SET) AP28', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-014', 'FRONT CONA BIG PASSENGER PCS AP16', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-015', 'REAR CONA SMALL PASSENGER PCS AP17', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-016', 'HOOD PIPE ASSEMBLY AP18', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-017', 'DIESEL TANK PANNEL (SET) AP19', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-018', 'FRONT FLOOR CORNER SAMOSA AP20', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-019', 'FRONT FLOOR REAR CONA (Set) AP21', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-020', 'REAR GUARD AP22', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-021', 'HALF CHASIS APE AP24', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-022', 'NECK APE', null, 'PRIMA', 'APEBO'],
        ['GNJ-SLC-002', 'SILENCER ASSY COMPACT BS3', null, 'GNJ', 'SLC'],
        ['GNJ-SLC-003', 'SILENCER ASSY BAJAJ RE 5 PORT', null, 'GNJ', 'SLC'],
        ['GNJ-MS-002', 'PROPELLER SHAFT BAJAJ BIG', null, 'GNJ', 'MS'],
        ['GNJ-SLC-004', 'SILENCER ASSY BAJAJ RE 25', null, 'GNJ', 'SLC'],
        ['GNJ-MS-003', 'PROPELLER SHAFT BAJAJ SMALL', null, 'GNJ', 'MS'],
        ['GNJ-MS-004', 'PROPELLER SHAFT WITHOUT PIN', null, 'GNJ', 'MS'],
        ['PRIMA-APEBO-023', 'ggggg', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-024', 'BODY PASSENGER APE AP01', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-025', 'REAR FALKA PASSENGER APE AP13', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-026', 'BODY REAR FLOOR PASSENGER AP23', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-027', 'LIGHT DOOM APE (SET) AP25', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-028', 'DASHBOARD APE AP27', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-029', 'REAR FALKA LOADING APE AP32', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-030', 'LOADING BODY XTRA LD APE AP33', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-031', 'SIDE FALKA XTRA LD APE AP35', null, 'PRIMA', 'APEBO'],
        ['PRIMA-APEBO-032', 'BODY REAR FLOOR XTRA LD AP38', null, 'PRIMA', 'APEBO'],
        ['PRIMA-BAJAJ-058', 'BODY ASSEMBLY 2-STROKE AB01', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-059', 'BODY ASSEMBLY 205CC AB01', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-060', 'BODY ASSEMBLY FL AB01', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-061', 'FRONT HALF BODY BS4 AB27', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-062', 'GLASS FRAME BS6 AB30', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-063', 'FRONT HALF BODY BS6 AB33', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-064', 'LIGHT DOOM BAJAJ (SET) AB36', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-065', 'DRIVER PARTITION ASSEMBLY AB39', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-066', 'SHOCKER BRACKET AB63', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-067', 'FRONT FLOOR 2ST+PLATE & Y-CHASIS AB74', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-068', 'FRONT FLOOR 205 +PLATE & Y-CHASIS AB84', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-069', 'FRONT FLOOR COMPACT+PLATE & Y-CHASIS AB85', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-070', 'Side Panel BS 4(Set)', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-071', 'curtain side pipe', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-072', 'SEAT BRACKET AB86', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-073', 'AIR CLEANER BRACKET AB87', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-MAHIN-001', 'FRONT FLOOR ALFA', null, 'PRIMA', 'MAHIN'],
        ['PRIMA-MAHIN-002', 'CENTER FLOOR ALFA', null, 'PRIMA', 'MAHIN'],
        ['PRIMA-MAHIN-003', 'REAR FALKA ALFA', null, 'PRIMA', 'MAHIN'],
        ['PRIMA-MAHIN-004', 'GLASS FRAME ALFA', null, 'PRIMA', 'MAHIN'],
        ['PRIMA-MAHIN-005', 'ENGINE BONNET ALFA', null, 'PRIMA', 'MAHIN'],
        ['PRIMA-BAJAJ-074', 'SIDE DOOR BS 6(SET)', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-075', 'SIDE SMALL DOOR BS 6', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-076', 'DERA FULL SET 205', null, 'PRIMA', 'BAJAJ'],
        ['GNJ-IMPORT-AB3FEC1918C93E0E', 'CYLINDER BLOCK KIT - 4 STROKE', null, 'GNJ', null],
        ['GNJ-IMPORT-A80BEF2CF033B0EF', 'BRAKE SHOE KIT - APE REAR LEFT', null, 'GNJ', null],
        ['GNJ-IMPORT-0DFA4AFB89C65D30', 'DOLLAR JUMBO RUBBER - COMPACT BLUE', null, 'GNJ', null],
        ['GNJ-IMPORT-BE2A827910AD5AFF', 'COIL PLATE - 175CC', null, 'GNJ', null],
        ['GNJ-IMPORT-0F55FECFD3AE1E28', 'OIL FILTER - GO330', null, 'GNJ', null],
        ['GNJ-IMPORT-42FD3B47B41C988C', 'PIAGGIO MODEL CABLES - DECOMPRESSION TRANSMISSION ASSY FOR ST B001505', null, 'GNJ', null],
        ['GNJ-IMPORT-95BD3FEF10A5C4C2', 'PIAGGIO MODEL CABLES - GASOLINE CONTROL TRANSMISSION ASSY 587631', null, 'GNJ', null],
        ['GNJ-IMPORT-C14EA30BD5C276FB', 'PIAGGIO MODEL CABLES - CABLE GEAR CONTROL ASSY DARK GREY 587628', null, 'GNJ', null],
        ['GNJ-IMPORT-8A3F82EFF64756A8', 'PIAGGIO MODEL CABLES - CLUTCH CONTROL TRANSMISSION ASSY 604779', null, 'GNJ', null],
        ['GNJ-IMPORT-9E14B522C83E35F3', 'SILENCER - BS 3', null, 'GNJ', null],
        ['GNJ-IMPORT-26274E579F358F31', 'PROPELLER SHAFT - BIG', null, 'GNJ', null],
        ['GNJ-IMPORT-9D23DB29C01E30DA', 'PROPELLER SHAFT - SMALL', null, 'GNJ', null],
        ['JMC-IMPORT-6076E8DC48490249', 'GASOLINE CONTROL TRANS', null, 'JMC', null],
        ['JMC-IMPORT-EAAD2F9A37766BF8', 'PIPE TO FEED PUMP', null, 'JMC', null],
        ['JMC-IMPORT-26BA90A4438558F2', 'FEED PUMP TO FILTER', null, 'JMC', null],
        ['JMC-IMPORT-385BB5157E7BCA37', 'PIPE FILTER TO FUEL PUMP', null, 'JMC', null],
        ['JMC-IMPORT-0100BA2463B2A2D8', 'PIPE OVERFLOW PIPE', null, 'JMC', null],
        ['PRIMA-BAJAJ-077', 'SIDE MUDGUARD 4 ST GREEN (SET)', null, 'PRIMA', 'BAJAJ', 'Green'],
        ['PRIMA-BAJAJ-078', 'SIDE MUDGUARD 4 ST RED (SET)', null, 'PRIMA', 'BAJAJ', 'Red'],
        ['PRIMA-BAJAJ-079', 'SIDE MUDGUARD 4 ST BLACK (SET)', null, 'PRIMA', 'BAJAJ', 'Black'],
        ['PRIMA-BAJAJ-080', 'SIDE MUDGUARD 4 ST GREY (SET)', null, 'PRIMA', 'BAJAJ', 'Grey'],
        ['PRIMA-BAJAJ-081', 'GLASS FRAME 205CC', null, 'PRIMA', 'BAJAJ'],
        ['PRIMA-BAJAJ-082', 'REAR GLASS FRAME', null, 'PRIMA', 'BAJAJ'],
    ];

    public function up(): void
    {
        $tenant = Tenant::query()->find(self::TENANT_ID);
        if ($tenant === null) {
            return;
        }

        // Its full name, or the slug the Mubarak invoice import (2026_12_05_000001) knows it by.
        if (self::comparable((string) $tenant->name) !== self::comparable(self::TENANT_NAME)
            && strtolower(trim((string) $tenant->slug)) !== self::TENANT_SLUG) {
            throw new RuntimeException('Tenant 16 is "'.$tenant->name.'", not '.self::TENANT_NAME.'; its catalogue was not imported.');
        }

        $counts = app(CurrentContext::class)->runForTenant($tenant, fn (): array => DB::transaction(fn (): array => $this->import()));

        Log::info('Diamond V Auto Lanka catalogue imported', $counts);
    }

    public function down(): void
    {
        // The products are theirs to keep using; nothing here is undone.
    }

    /** @return array<string, int> */
    private function import(): array
    {
        $unit = UnitOfMeasure::findByCode(UnitOfMeasure::EACH);
        $active = Status::idOf(Status::CTX_SUPPLIER, Status::SUPPLIER_ACTIVE);
        if ($unit === null || $active === null) {
            throw new RuntimeException(self::TENANT_NAME.' is missing the EACH unit or the active supplier status.');
        }

        $counts = ['products_created' => 0, 'products_updated' => 0, 'products_left_deleted' => 0, 'colors' => 0];
        $department = $this->department();

        $mains = [];
        $suppliers = [];
        foreach (self::MAIN_CATEGORIES as $code => [$name, $description]) {
            $mains[$code] = $this->mainCategory($department, $code, $name, $description);
            $suppliers[$code] = $this->supplier($description ?? $name, $active);
        }

        $subs = [];
        foreach (self::SUB_CATEGORIES as [$mainCode, $code, $name]) {
            $subs[$mainCode.'>'.$code] = $this->subCategory($department, $mains[$mainCode], $code, $name);
        }

        // Once products have a supplier of their own (products.supplier_id),
        // each is its catalogue's.
        $ownSupplier = Schema::hasColumn('products', 'supplier_id');
        $barcodes = app(ProductBarcodes::class);

        foreach (self::PRODUCTS as $row) {
            [$sku, $name, $barcode, $mainCode, $subCode] = $row;
            $color = $row[5] ?? null;
            $barcode = ProductBarcodes::normalize($barcode);

            $product = Product::withTrashed()->where('sku', $sku)->first();
            if ($product?->trashed()) {
                $counts['products_left_deleted']++;

                continue;
            }

            if ($barcode !== null) {
                $holder = Product::query()->where('barcode', $barcode)->when($product, fn ($q) => $q->whereKeyNot($product->getKey()))->first();
                if ($holder !== null) {
                    throw new RuntimeException("Barcode {$barcode} of {$sku} ({$name}) is already on {$holder->sku} ({$holder->name}).");
                }
            }

            $values = [
                'name' => $name,
                'department_id' => $department->id,
                'main_category_id' => $mains[$mainCode]->id,
                'sub_category_id' => $subCode === null ? null : $subs[$mainCode.'>'.$subCode]->id,
            ];

            if ($product === null) {
                $product = new Product($values + [
                    'sku' => $sku,
                    'barcode' => $barcode ?? $barcodes->autoFor($sku),
                    'base_unit_id' => $unit->id,
                    'vat_rate' => 0,
                    'is_active' => true,
                ] + $unit->trackingDefaults());
                $counts['products_created']++;
            } else {
                // A product with no barcode (the Mubarak import left them
                // blank) gets its SKU, as every new product does.
                $barcode ??= ProductBarcodes::normalize($product->barcode) === null ? $barcodes->autoFor($sku) : null;
                $product->fill($values + ($barcode !== null ? ['barcode' => $barcode] : []));
                $counts['products_updated']++;
            }

            if ($ownSupplier) {
                $product->setAttribute('supplier_id', $suppliers[$mainCode]->id);
            }
            $product->save();

            if ($color !== null) {
                ProductAttribute::query()->updateOrCreate(
                    ['product_id' => $product->id, 'key' => self::COLOR],
                    ['value' => $color, 'sort_order' => 0],
                );
                $counts['colors']++;
            }
        }

        return $counts + ['main_categories' => count($mains), 'sub_categories' => count($subs), 'suppliers' => count($suppliers)];
    }

    private function department(): Department
    {
        $department = Department::withTrashed()->where('name', self::DEPARTMENT)->first();

        if ($department === null) {
            return Department::query()->create([
                'name' => self::DEPARTMENT,
                'sort_code' => SortCodeGenerator::generate(Department::class, 'GEN', 'GEN'),
                'is_active' => true,
            ]);
        }

        if ($department->trashed() || ! $department->is_active) {
            throw new RuntimeException(self::TENANT_NAME.'\'s General department is deleted or inactive; restore it before importing the catalogue.');
        }

        return $department;
    }

    private function mainCategory(Department $department, string $code, string $name, ?string $description): MainCategory
    {
        $category = MainCategory::withTrashed()->where('department_id', $department->id)->where('name', $name)->first();

        if ($category === null) {
            return MainCategory::query()->create([
                'department_id' => $department->id,
                'name' => $name,
                'sort_code' => MainCategory::withTrashed()->where('sort_code', $code)->exists()
                    ? SortCodeGenerator::generate(MainCategory::class, $name, 'CAT')
                    : $code,
                'description' => $description,
                'is_active' => true,
                'is_system' => false,
            ]);
        }

        if ($category->trashed() || $category->is_system) {
            throw new RuntimeException(self::TENANT_NAME." main category {$name} is deleted or reserved for system use.");
        }

        return $category;
    }

    private function subCategory(Department $department, MainCategory $main, string $code, string $name): SubCategory
    {
        $category = SubCategory::withTrashed()->where('main_category_id', $main->id)->where('name', $name)->first();

        if ($category === null) {
            return SubCategory::query()->create([
                'department_id' => $department->id,
                'main_category_id' => $main->id,
                'name' => $name,
                'sort_code' => SubCategory::withTrashed()->where('main_category_id', $main->id)->where('sort_code', $code)->exists()
                    ? SortCodeGenerator::generate(SubCategory::class, $name, 'SUB')
                    : $code,
                'is_active' => true,
            ]);
        }

        if ($category->trashed()) {
            throw new RuntimeException(self::TENANT_NAME." sub category {$main->name} › {$name} is deleted.");
        }

        return $category;
    }

    private function supplier(string $name, int $activeStatusId): Supplier
    {
        return Supplier::query()->where('name', $name)->first()
            ?? Supplier::query()->create(['name' => $name, 'status_id' => $activeStatusId]);
    }

    /** "Diamond V Auto Lanka (Pvt) Ltd." and the like are the same name. */
    private static function comparable(string $name): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower($name)) ?? '';
    }
};

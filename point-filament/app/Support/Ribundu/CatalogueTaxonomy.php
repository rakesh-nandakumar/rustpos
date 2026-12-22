<?php

namespace App\Support\Ribundu;

/**
 * Turns a row of the Ribundu (PBI Food City) barcode workbook into the
 * category, subcategory and unit of measure this application actually uses.
 *
 * WHY THIS EXISTS
 * ---------------
 * The workbook has no main category at all, and its "Parent Group" column is a
 * brand / distributor grouping, not a merchandise group. Filing a whole group
 * under one department misplaces roughly 29% of the catalogue: COLOMBO holds
 * 561 items that are only 37% one department (spices, seafood, salt, candles,
 * kitchen tools), PBI is 26%, and UNILIVER mixes Sunlight detergent, Astra
 * margarine, Viva malt drink and Lux soap under one name.
 *
 * So the department is decided from the PRODUCT NAME, in this order:
 *
 *   1. {@see RULES} — ordered keyword rules over the uppercased name. The
 *      first keyword that appears anywhere in the name wins, so the list runs
 *      most-specific first (BABY before SKIN, so "BABY SOAP" is baby care).
 *   2. {@see GROUP_FALLBACK} — when no keyword matches, the source group's
 *      usual department, landing the product in that department's general
 *      subcategory.
 *   3. {@see FALLBACK} — General › Uncategorised.
 *
 * The source group itself is never thrown away: the seeder writes it onto
 * every product as a "Source Group" attribute (and as "Brand" when the group
 * really is a brand rather than a distributor), so the client can still filter
 * and report the way their old system did.
 */
class CatalogueTaxonomy
{
    /** Department sort codes double as the SKU prefix: {MAIN}-{SUB}-{SEQ:3}. */
    public const DEPARTMENTS = [
        'BEV' => 'Beverages',
        'DAIRY' => 'Dairy & Chilled',
        'BAKE' => 'Bakery & Biscuits',
        'SNACK' => 'Snacks & Confectionery',
        'GROC' => 'Grocery & Provisions',
        'FRESH' => 'Fresh Food',
        'BABY' => 'Baby & Infant',
        'PCARE' => 'Personal Care',
        'HLTH' => 'Health & Wellness',
        'HOME' => 'Home Care',
        'HOUSE' => 'Household & Hardware',
        'GEN' => 'General',
    ];

    /** main sort_code => [sub sort_code => name]. First entry is the department default. */
    public const SUBCATEGORIES = [
        'BEV' => [
            'SOFT' => 'Soft Drinks',
            'JUICE' => 'Juices & Cordials',
            'WATER' => 'Water & Energy Drinks',
            'HOTBEV' => 'Tea, Coffee & Malt',
        ],
        'DAIRY' => [
            'MILK' => 'Milk, Yoghurt & Curd',
            'MPWD' => 'Milk Powder',
            'CHEGG' => 'Cheese, Butter & Eggs',
            'FROZEN' => 'Frozen & Chilled',
        ],
        'BAKE' => [
            'BISC' => 'Biscuits & Cookies',
            'CAKE' => 'Cakes & Bakery',
        ],
        'SNACK' => [
            'CONF' => 'Chocolate & Confectionery',
            'SAVOURY' => 'Chips & Savoury Snacks',
        ],
        'GROC' => [
            'GENGRO' => 'General Grocery',
            'RICE' => 'Rice, Grains & Pulses',
            'FLOUR' => 'Flour & Baking',
            'OIL' => 'Cooking Oil & Ghee',
            'SUGAR' => 'Sugar, Salt & Sweeteners',
            'SPICE' => 'Spices & Curry Powder',
            'SAUCE' => 'Sauces, Jams & Spreads',
            'NOODLE' => 'Noodles, Pasta & Instant',
            'CANNED' => 'Canned & Preserved',
            'DRYPRO' => 'Dry Provisions',
        ],
        'FRESH' => [
            'PRODUCE' => 'Fresh Produce',
            'MEATFISH' => 'Meat & Seafood',
        ],
        'BABY' => [
            'BABYCARE' => 'Baby Care',
            'DIAPER' => 'Diapers & Wipes',
            'INFANT' => 'Infant Milk & Food',
        ],
        'PCARE' => [
            'SKIN' => 'Skin & Body Care',
            'HAIR' => 'Hair Care',
            'SOAP' => 'Soap & Bath',
            'ORAL' => 'Oral Care',
            'FRAG' => 'Deodorant & Fragrance',
            'GROOM' => 'Shaving & Grooming',
            'FEMCARE' => 'Feminine Care',
        ],
        'HLTH' => [
            'AYUR' => 'Ayurveda & Herbal',
            'OTC' => 'Pharmacy & First Aid',
        ],
        'HOME' => [
            'CLEAN' => 'Dishwash & Cleaners',
            'LAUNDRY' => 'Laundry',
            'AIRPEST' => 'Air Care & Pest Control',
        ],
        'HOUSE' => [
            'KITCHEN' => 'Kitchenware & Plastics',
            'TISSUE' => 'Tissue & Disposables',
            'ELEC' => 'Electrical & Hardware',
            'STATION' => 'Stationery',
            'PARTY' => 'Party & Gifts',
        ],
        'GEN' => [
            'MISC' => 'Uncategorised',
        ],
    ];

    public const FALLBACK = ['GEN', 'MISC'];

    /**
     * Ordered [main, sub, keywords]. The first keyword found in the
     * NORMALISED product name wins, so order is significance order, not
     * alphabetical.
     *
     * Names are normalised by {@see normalise()} before matching: uppercased,
     * every non-alphanumeric run collapsed to a single space, and wrapped in
     * one leading and trailing space. So a keyword written with surrounding
     * spaces (' COLA ') only matches a whole word, while a bare fragment
     * ('SHAMPO') still matches inside one ('SHAMPOO'). Get this wrong and
     * substrings bite: unpadded 'COLA' matches CHOCOLATE, which filed 148
     * chocolate lines under Soft Drinks.
     *
     * @var array<int, array{0:string, 1:string, 2:array<int, string>}>
     */
    public const RULES = [
        // Guards for known substring collisions, before anything else claims them.
        ['GROC', 'FLOUR', ['BAKING SODA', 'BAKING POWDER']],
        ['GROC', 'NOODLE', ['NOODLE']],
        ['GROC', 'SPICE', ['ANCHOR CHILLI', 'ANCHOR MEAT', 'ANCHOR CURRY', 'ANCHOR PEPPER']],
        ['DAIRY', 'MILK', ['ANCHOR FRESH MILK', 'ANCHOR NEWDALE', 'ANCHOR DRINK', 'ANCHOR DRIN', 'ANCHOR YOG']],
        ['BAKE', 'BISC', ['CREAM CRACK', 'CUSTERD', 'CUSTARD', 'ORANGE CREAM', 'MILK SHORT']],

        // Baby before Personal Care: "BABY SOAP" and "BABY OIL" are baby care.
        ['BABY', 'DIAPER', ['DIAPER', 'PAMPERS', 'PEMPERS', 'HUGGIES', 'NAPPY', 'CUDDLES', 'EZY PANTS', 'EAY PANTS', 'WET WIPE', 'BABY WIPE']],
        ['BABY', 'INFANT', ['LACTOGEN', 'NANGROW', 'NAN HMO', 'CERELAC', 'ENFAGROW', 'ENFAMIL', 'ENFAMAMA', 'COW CATE', 'NESPRAY', 'ANMUM', 'SIMILAC', 'BABY FOOD', 'BABY CEREAL', 'PEDIASURE', ' NAN ']],
        ['BABY', 'BABYCARE', ['BABY', 'CHERAMY', 'KODOMO', 'FARLIN', 'PRETTY BABY', 'ROSE BABY', 'JOHNSONS', ' BC ', 'INFANT']],

        ['BEV', 'SOFT', ['COCA', ' COKE ', 'PEPSI', ' 7UP ', '7STAR', 'SPRITE', 'FANTA', 'MIRINDA', 'CREAM SODA', 'GINGER BEER', ' SODA ', ' COLA ', 'NECTO', ' EH ', 'ELEPHANT HOUSE', 'LEMONADE', 'ORANGE BARLEY', 'SOFT DRINK', 'CAMPA']],
        ['BEV', 'HOTBEV', ['NESCAFE', 'NESTOMALT', 'NESTOMOLT', 'NESTOMAIT', 'NESTEA', 'MILO', 'HORLICK', 'OVALTIN', 'MALTED', 'MALT DRINK', 'BROOKE BOND', 'WATAWALA', 'STEUARTS', 'KOTAGALA', 'TALAWAKELLE', 'ZESTA', 'CEYLONTA', 'COFFEE', 'COFFE', ' TEA ', 'TEABAG']],
        ['BEV', 'JUICE', ['NECTAR', 'JUICE', 'CORDIAL', 'SUNQUICK', 'FRUIT DRINK', 'TAMARIND DRINK', 'BASIL SEED', 'MILK SHAKE', 'SMOOTHIE', 'SQUASH', 'VINUT', 'KING COCONUT', 'COCO FRESH', ' TANG ']],
        ['BEV', 'WATER', ['MINERAL WATER', 'DRINKING WATER', 'AQUAFINA', 'AGUAFINA', 'AQUFA', 'KINLEY', 'REDBULL', 'RED BULL', 'RED BOOST', 'ENERGY DRINK', 'MAX DRINK', ' NRG ']],

        ['DAIRY', 'MPWD', ['MILK POWDER', 'MILK PWR', 'MILK PWDR', 'FULL CREAM MILK', 'ANCHOR', 'RATHTHI', 'LAKSPRAY', 'HIGHLAND']],
        ['DAIRY', 'FROZEN', ['ICE CREAM', 'ICECREAM', 'FROZEN', 'SAUSAGE', 'MEAT BALL', 'NUGGET', 'BAIRAHA', 'IMO CHICK', 'BACON']],
        ['DAIRY', 'CHEGG', ['CHEESE', 'MARGARINE', 'ASTRA', ' EGG', 'YELLOW BUTTER', 'TABLE BUTTER', 'HAPPY COW']],
        ['DAIRY', 'MILK', ['YOGHURT', 'YOGURT', ' CURD ', 'FRESH MILK', ' UHT ', 'AMBEWELA', 'KOTMALE', 'KOTHMALE', 'KRIOLLO', 'BUTTER MILK', 'FLAVOURED MILK']],

        ['BAKE', 'BISC', ['BISCUIT', 'BISCIT', 'COOKIE', 'CRACKER', 'MARIE', 'MAREE', 'LEMON PUFF', 'WAFER', 'MUNCHEE', 'MALIBAN', 'CHERISH', 'RITSBURY', 'RITZBUARY', 'TIKIRI', 'OATIES', 'KRISCO']],
        ['BAKE', 'CAKE', ['CAKE', 'BREAD', ' BUNS ', 'ICING', 'MAURIPAN', 'YEAST', 'URBAN OVEN', 'GLORIPAN', 'PASTRY', 'MUFFIN']],

        ['SNACK', 'CONF', ['CHOCO', 'CHOCLATE', 'CHOKO', 'CHOKY', ' CHOK ', 'CANDY', 'TOFFEE', 'MENTOS', 'ALPENLIEB', 'KINDER', 'CHEWINGUM', 'CHEWING GUM', 'BUBULGUM', 'BUBBLE GUM', ' GUM ', 'BATOOK', 'BATTOK', 'JELLY', 'MARSMELLOW', 'MARSHMELLOW', 'REVELLO', 'KANDOS', 'LOLLY', 'TRUFELLA', 'SNICKERS', 'DAIRY MILK', 'WATALAPPAM', 'PEPPERMINT', 'SOAN PAPDI', 'SON PAPADI', 'SEENI', 'MURUKKU', 'SWEET']],
        ['SNACK', 'SAVOURY', ['CHIPS', 'MIXTURE', 'CRISP', 'PEANUT', 'KADALA', 'POP CORN', 'POPCORN', 'SNACKER', 'BITES', 'BOONDHI', 'BONDHI', ' BITS ', 'PISTA', 'CASHEW', 'ALMOND', 'AMOND', ' NUTS ', ' NUT ', 'MR POP']],

        ['GROC', 'SPICE', ['CHILLI', 'CHILI', 'TURMERIC', 'MANJAL', 'PEPPER', 'CURRY', 'MASALA', 'CORIANDER', 'KOTHAMALLI', 'CUMIN', 'FENNEL', 'MUSTARD', 'CINNAMON', 'CARDAMOM', 'GORAKA', 'SPICE', ' MIRIS', 'KOTTU', 'SEASON', 'RASAM', 'MALDIVE FISH', 'UMBALAKADA', 'GARLIC', 'GINGER', 'SATHIKKA', 'PERUNGAYAM', 'ASAFOETIDA', 'BIRIYANI', 'TANDOORI', 'AMBUL THIYAL', 'MIRISATA', 'KIRATA', 'STOCK POWDER', 'VANILLA', 'VANILA', 'CLOURING', 'COLOURING', 'ESSENCE', 'ASAMODAGAM', 'GARAM']],
        ['GROC', 'SAUCE', ['SAUCE', ' JAM ', 'KETCHUP', 'MAYONNAISE', 'PEANUT BUTTER', 'CHUTNEY', 'PICKLE', 'SAMBOL', 'VINEGAR', 'PASTE', 'MARMALADE', 'OLIVES', 'SPREAD']],
        ['GROC', 'NOODLE', ['NOODLE', 'PASTA', 'MACARONI', 'SPAGHET', 'INSTANT', 'MAGGI', 'SAMAPOSHA', 'CEREAL', ' OATS ', 'CORNFLAKE', 'KELLOGG', 'KNOOR', 'KNORR', ' SOUP ', 'VERMICELLI']],
        ['GROC', 'RICE', ['RICE', 'DHAL', 'DHALL', 'PARIPU', 'COWPEA', 'GREEN GRAM', 'KOLLU', 'WATAANA', 'CHICK PEA', 'ULUNTHU', 'SOYA', 'KURAKKAN', ' MUNG', ' GRAM ', 'DOUBLE BEAN', 'DAUBLE BEAN', 'BEANS', 'LENTIL', 'BADAM MIX', 'PAYASAM', 'PLAMS', 'BASMATHI', ' AVAL ', 'BARLEY', 'ANDUBOLA', 'GINGELLY']],
        ['GROC', 'FLOUR', ['FLOUR', ' PITI', 'RULAN', ' ATTA ', 'HOPPER', 'CASSAVA', 'SOOKIRI', 'AASHIRVAAD', 'SEMOLINA']],
        ['GROC', 'OIL', ['COCONUT OIL', 'COOKING OIL', 'SUNFLOWER', 'GHEE', 'PALM OIL', ' OIL ', ' OIL']],
        ['GROC', 'SUGAR', ['SUGAR', ' SALT ', 'TREACLE', 'HONEY', 'JAGGERY', 'HAKURU', 'GOLDEN SYRUP', 'PELWATHA', 'PELWATTE']],
        ['GROC', 'CANNED', ['MACKEREL', 'TUNA', 'SARDINE', 'BAKED BEAN', 'MUSHROOM', 'CANNED', 'BABY CORN', 'GREEN PEAS', 'SWEET CORN']],
        ['GROC', 'DRYPRO', ['PAPADAM', 'PAPPADAM', 'SPRATS', 'KARAVALA', 'DRY FISH', 'LUNU BAHI', 'MALDIVE', 'BOMBILI', 'HAAL MESSO', 'DATES', 'KISMIS', 'RAISIN']],

        ['PCARE', 'HAIR', ['SHAMPOO', 'SHAMPO', 'SMPOO', 'SHMPO', 'SHAMP', 'CONDITIO', 'CONDITO', 'HAIR OIL', 'HAIR GEL', 'HAIR WAX', 'HAIR CARE', 'HAIR FALL', 'HAIR COLOR', 'HAIR COLOUR', 'HAIR DYE', 'HENNA', 'KERATIN', 'SUNSILK', 'DOVE', 'DANDEX', 'KUMARIKA', 'DREAMRON', 'CLEAR MEN', 'HEAD SHOULD', 'KESHA', 'HAIR']],
        ['PCARE', 'ORAL', ['TOOTHPASTE', 'TOOTH PAST', 'TOOTH BRUSH', 'TOOTHBRUSH', ' T B ', 'SUDANTHA', 'SIGNAL', 'CLOGARD', 'MOUTH WASH', ' M WSH ', ' TP ', 'DENTAL', 'SENSODYNE', 'COLGATE', 'CLOSE UP', 'TOOTH']],
        ['PCARE', 'GROOM', ['RAZOR', 'GILLET', 'SHAVE', 'BLADE', 'TRIMMER', 'VEET', ' COMB', ' NAIL', 'HAIR DRYER', 'COTTON BUT', 'COTTON BUD', 'TWEEZER', 'PEDICURE', 'MANICURE', 'SHOE SHINE', 'POTTU']],
        ['PCARE', 'FRAG', ['PERFUME', 'PARFUM', 'COLOGNE', 'COLOGN', 'TALC', 'BODY SPRAY', 'FOGG', 'REXONA', 'EAU DE', ' DEO', 'ENCHANTEUR', 'AMRITHA']],
        ['PCARE', 'SOAP', ['SOAP', 'BODY WASH', 'HAND WASH', 'HAND WSH', 'SHOWER', 'LIFEBUOY', ' LUX ', 'BATH STONE', 'PEARS', ' BW ', 'BATH SPONCH', 'BATH SPONG']],
        ['PCARE', 'FEMCARE', ['SANITARY', 'WHISPER', 'SOFTEX', 'PANTY LINER', 'MATERNITY', 'DRITEX', ' WINGS ']],
        ['PCARE', 'SKIN', ['FACE WASH', 'FACE CREAM', ' F W ', ' FW ', 'BODY LOTION', 'BODY MILK', ' B MILK', 'LOTION', ' LTN', 'MOISTURI', 'FACE', ' SKIN', 'VASELINE', 'PONDS', 'SCRUB', 'TONER', 'ALOE', 'ALOVERA', 'WHITENING', 'CLEANSING', 'REMOVER', 'GLOW GEL', 'SUNSCREEN', 'PIMPLE', 'BEAUTY CREAM', 'BEUTY', 'CREAM']],

        ['HLTH', 'AYUR', ['SAMAHAN', 'SIDDALEPA', 'SIDDHALEPA', 'SRILEPA', 'BALM', 'AYUSH', 'HERBAL', 'LINK NATURAL', 'THRIPHALA', 'CHANDANALEPA', 'CHANDANALEPHA', 'MAHOSHADA', 'SWASTHA', 'NEEROGA', 'HELA HERB', 'VENIVEL', 'WATHAVIDURANGA', 'MUSCLEGARD']],
        ['HLTH', 'OTC', ['PANADOL', 'PARACETAMOL', 'STREPSILS', 'IODEX', 'PLASTER', ' ENO ', 'BANDAGE', 'VICKS', 'GLUCOSE', 'VITAMIN', 'TABLET', ' TAB ', 'THERMOMETER', 'FIRST AID', 'SANITIZER', 'CONDOM']],

        ['HOME', 'LAUNDRY', ['DETERG', 'WASHING POWDER', 'SUNLIGHT', ' SURF', ' DIVA ', 'COMFORT', 'BLEACH', 'LAUNDRY', 'WHITENER', 'BLUE LIQ', ' WIZZ ', 'FABRIC']],
        ['HOME', 'AIRPEST', ['AIR FRESHEN', 'AIR FRESHNER', 'AIR JEL', 'AIR POCKET', 'MORTEIN', 'MOTEIN', 'BAYGON', 'GOOD KNIGHT', 'ALL OUT', 'MOSQUITO', 'INSECT', 'VAP REFILL', 'KAPURUBOLA', 'NAPHTHALENE', 'INCENSE', 'INSENCE', 'DHOOP']],
        ['HOME', 'CLEAN', ['DISH WASH', 'DISHWASH', 'GLASS CLEANER', ' TILE ', ' FLOOR ', 'HARPIC', 'HARPIK', 'LYSOL', 'CLOREX', 'COLOREX', 'CLEANER', 'POLISH', 'TOILET', 'SCRUB PAD', 'DETOL', 'DETTOL', 'DISINFECT', 'CAR WASH', 'TEEPOL', 'SAFEOL']],

        ['HOUSE', 'TISSUE', ['TISSUE', 'SERVIT', 'GARBAGE BAG', ' FOIL ', 'CLING', 'LUNCH SHEET', 'PAPER CUP', 'STRAW', 'POLYTHENE', 'SHOPPING BAG', 'NAPKIN', 'KITCHEN WIPE']],
        ['HOUSE', 'ELEC', [' LED ', 'BULB', 'BATTERY', 'ELECTRIC', 'SCREWDRIVER', 'TORCH', 'BATTARY', 'SOCKET', 'EXTENSION', 'ADAPTOR', 'CHARGER', 'EARPHONE']],
        ['HOUSE', 'STATION', ['PENCIL', 'ERASER', 'SHARPENER', ' BOOK ', ' PEN ', 'MARKER', 'STAPLER', 'ENVELOPE']],
        ['HOUSE', 'PARTY', ['BALLOON', ' TOY ', ' GIFT', ' B D ', 'BIRTHDAY', 'BIRTH DAY', 'PARTY', 'CANDLE']],
        ['HOUSE', 'KITCHEN', ['BOTTLE', 'PLATE', 'SPOON', 'KNIFE', 'BUCKET', 'BASIN', 'CONTAINER', 'LUNCH BOX', 'GRATER', 'CHOPER', 'CHOPPER', 'STRAINER', 'BROOM', 'BRUSH', 'MATCH', 'LIGHTER', 'BARBEQ', 'BARBECUE', 'SOAP CASE', ' TRAY ', 'FLASK', 'THERMOS', ' BOWL ', 'STICK', ' CUP ', ' MAT ', ' BAG ', 'SPONGE']],

        ['FRESH', 'MEATFISH', ['PRAWN', 'SHRIMP', 'IRAAL', 'SEA FISH', 'TOP FISH', 'SOUTHERN FISH', 'PESCADO', ' ISSO ', 'KOONISSO', 'CHICKEN', ' MEAT ']],
        ['FRESH', 'PRODUCE', [' KG ', 'VEGETABEL', 'VEGETABLE', 'FRUITS', 'POTATO', ' ONION']],
    ];

    /**
     * Source group => department, used only when no keyword matched. Groups
     * that are genuinely mixed distributors (COLOMBO, PBI, GENERAL, IMPORT)
     * are deliberately absent: their leftovers belong in General, not in a
     * department picked by majority vote.
     *
     * @var array<string, string>
     */
    public const GROUP_FALLBACK = [
        // Personal care houses
        '4REVER' => 'PCARE', 'SHELLO' => 'PCARE', 'DREAMRON' => 'PCARE', 'NATURE SECRATS' => 'PCARE',
        'BELLOSE' => 'PCARE', 'VELONA' => 'PCARE', 'EMAMI' => 'PCARE',
        'MEERA' => 'PCARE', 'NYLE' => 'PCARE', 'CLEAR' => 'PCARE', 'FANCY' => 'PCARE',
        'SANTHOOR' => 'PCARE', 'HIMALAYA' => 'PCARE', 'JANAT' => 'PCARE', 'CHIK' => 'PCARE',
        'KARTHIKA' => 'PCARE', 'HIMANI' => 'PCARE', 'EDINBOROUGH' => 'PCARE', 'CHELLO' => 'PCARE',
        'AURICA' => 'PCARE', 'ZARA' => 'PCARE', 'ABHA' => 'PCARE', 'DARLY BUTLAR' => 'PCARE',
        'AMRITHA' => 'PCARE', 'MAILADY' => 'PCARE', 'NEW PRETTY BABY' => 'BABY',
        'WILLIAMS TRENDY' => 'PCARE', 'SPINNER' => 'PCARE', 'MITY' => 'PCARE', 'KVC' => 'PCARE',
        'BINU' => 'PCARE', 'RASHIKA' => 'PCARE', 'IRESHA' => 'PCARE', 'SHEHARA' => 'PCARE',
        'NILMINI' => 'PCARE', 'REBECAA' => 'PCARE', 'SANODA' => 'PCARE', 'CAREWELL' => 'PCARE',
        'FRENDY' => 'PCARE', 'CALIN' => 'PCARE', 'UNILIVER' => 'PCARE', 'HEMAS' => 'PCARE',
        'UTN' => 'PCARE', 'FOGG' => 'PCARE', 'GILLET' => 'PCARE', 'PARACHUTE' => 'PCARE',
        'VEET' => 'PCARE', 'REXONA' => 'PCARE', 'SAFE GURD' => 'PCARE', 'KHOMBA' => 'PCARE',
        'EVA' => 'PCARE', 'HEAD&SHOULDERS' => 'PCARE', 'MAC' => 'PCARE', 'SERA' => 'PCARE',

        // Health / ayurveda
        'SIDDHALEPA' => 'HLTH', 'LINK' => 'HLTH', 'MORISON' => 'HLTH', 'DSG HERBAL' => 'HLTH',
        'SWABHA CEYLON' => 'HLTH', 'CHANDANALEPA' => 'HLTH', 'HERBAL' => 'HLTH',
        'NEEROGA' => 'HLTH', 'SUWANDA' => 'HLTH', 'PANADOL' => 'HLTH', 'LIVER' => 'HLTH',
        'AMA RASA' => 'HLTH', 'ST ANTHONY' => 'HLTH', 'GLUCOSE' => 'HLTH', 'WITAL' => 'HLTH',

        // Home care
        'DASH' => 'HOME', 'RAKIT' => 'HOME', 'SUNLIGHT' => 'HOME', 'MORTEIN' => 'HOME',
        'GOOD KNIGHT' => 'HOME', 'HIT' => 'HOME', 'BAYGON' => 'HOME', 'TEEPOL' => 'HOME',
        'SAPUMAL' => 'HOME', 'BRITOL' => 'HOME', 'JET MATCHES' => 'HOME', 'ROBIN' => 'HOME',
        'DETOL' => 'HOME', 'NILMA' => 'HOME', 'STAR SAODA' => 'HOME', 'KINGDO' => 'HOME',
        'CYCLE' => 'HOME',

        // Beverages
        'COCO COLA' => 'BEV', 'COCACOLA NWE' => 'BEV', 'PEPSI' => 'BEV', '7UP' => 'BEV',
        'RED COLA' => 'BEV', 'SUN CRUSH' => 'BEV', 'MAX DRINK' => 'BEV', 'COCO FRESH' => 'BEV',
        'SUNQUICK' => 'BEV', 'ELEPHANT HOUSE' => 'BEV', 'KINLEY' => 'BEV', 'REDBULL' => 'BEV',
        'RED BOOST' => 'BEV', 'LIPTON' => 'BEV', 'WATAWALA' => 'BEV', 'ZESTA' => 'BEV',
        'STEUARTS' => 'BEV', 'KOTAGALA' => 'BEV', 'TALAWAKELLE' => 'BEV', 'MALWATTE' => 'BEV',
        'BROOKE BOND' => 'BEV', 'TANG' => 'BEV', 'AQUFA' => 'BEV', 'NESTAMOLT' => 'BEV',
        'HIMALAYAN' => 'BEV', 'POLAR' => 'BEV', 'JOJO' => 'BEV', 'N-JOY' => 'BEV', 'OMIL' => 'BEV',
        'COLA DISTRIBUTORS' => 'BEV', 'MAX' => 'BEV',

        // Dairy
        'ANCHOR MILK POWDER' => 'DAIRY', 'ANCHOR' => 'DAIRY', 'AMBEWELA' => 'DAIRY',
        'KOTMALE' => 'DAIRY', 'KOTHMLE' => 'DAIRY', 'HIGHLAND' => 'DAIRY', 'RICH LIFE' => 'DAIRY',
        'RICHLIFE' => 'DAIRY', 'PURE DALE' => 'DAIRY', 'LAKSPRAY' => 'DAIRY', 'HAPPY COW' => 'DAIRY',
        'KRIOLLO MILKY' => 'DAIRY', 'MALIBAN KIRI' => 'DAIRY', 'SOORIYA' => 'DAIRY',
        'RED COW' => 'DAIRY', 'BAIRAHA' => 'DAIRY', 'LITTLE LION' => 'DAIRY', 'SOORIYA KIRI' => 'DAIRY',
        'ENFAGROW' => 'BABY',

        // Bakery
        'MALIBAN' => 'BAKE', 'MUNCHEE' => 'BAKE', 'RITSBURY' => 'BAKE', 'CHERISH' => 'BAKE',
        'USWATTE' => 'BAKE', 'HARISCHANDRA' => 'BAKE', 'ABC BISCUIT' => 'BAKE',
        'BADULLA BISCUIT' => 'BAKE', 'LUCKYLAND' => 'BAKE', 'LITTLE BAKERS' => 'BAKE',
        'SS CAKE' => 'BAKE', 'MAURI' => 'BAKE', 'MAURIPAN' => 'BAKE', 'URBAN OVEN' => 'BAKE',
        'GLORIPAN' => 'BAKE',

        // Snacks
        'SWEETS' => 'SNACK', 'KANDOS' => 'SNACK', 'KENDOS' => 'SNACK', 'DAINTEE' => 'SNACK',
        'ALPENLIEBE' => 'SNACK', 'MENTOS' => 'SNACK', 'SOAN PAPDI' => 'SNACK', 'AAHAA' => 'SNACK',
        'KANDY SWEET' => 'SNACK', 'MOMS MAGIC' => 'SNACK', 'GINIRAJA' => 'SNACK',
        'CHAMPION' => 'SNACK', 'TURKEY' => 'SNACK', 'DELISH' => 'SNACK',

        // Grocery
        'MD' => 'GROC', 'KIST' => 'GROC', 'MOTHA' => 'GROC', 'RAIGAM' => 'GROC', 'PRIMA' => 'GROC',
        'MAS' => 'GROC', 'CATCH' => 'GROC', 'AACHI' => 'GROC', 'SAKTHI' => 'GROC',
        'ANCHOR CHILLI' => 'GROC', 'DINO CHILLI' => 'GROC', 'RUHUNU' => 'GROC',
        'LANKA SOY' => 'GROC', 'DIAMOND' => 'GROC', 'FORTUNE' => 'GROC', 'RUCHII' => 'GROC',
        'MY FRESH' => 'GROC', 'WIJAYA' => 'GROC', 'LAKMEE' => 'GROC', 'MDK' => 'GROC',
        'NADITH' => 'GROC', 'JEEWAKA' => 'GROC', 'SANDUN' => 'GROC', 'SAMINDU' => 'GROC',
        'MAGNA' => 'GROC', 'MAAM' => 'GROC', 'SAPTHAMI' => 'GROC', 'RANVAN' => 'GROC',
        'RAVAN' => 'GROC', 'WELLASA' => 'GROC', 'MIHIKATHA' => 'GROC',
        'SIYAMBALANDUVA FOODS' => 'GROC', 'DOLPHIN-PAPADAM' => 'GROC', 'KARAVALA' => 'GROC',
        'SEA FISH' => 'FRESH', 'TOP FISH' => 'FRESH', 'TUNA' => 'GROC', 'SOUTHERN FISH' => 'FRESH',
        'PESCADO' => 'FRESH', 'CEYLON SALT' => 'GROC', 'PELWATHA' => 'GROC', 'PELWATTE' => 'GROC',
        'MR.GOLD' => 'GROC', 'GOYA' => 'GROC', 'DIL' => 'GROC', 'DILL FOOD' => 'GROC',
        'SMAK' => 'GROC', 'DIANA' => 'GROC', 'MAGIC' => 'GROC', 'GOLDI' => 'GROC',
        'MARVEL' => 'GROC', 'SCAN' => 'GROC', 'DELMEGE' => 'GROC', 'CENTURY' => 'GROC',
        'OCEAN' => 'GROC', 'RASOJA' => 'GROC', 'MAWELI' => 'GROC', 'MP' => 'GROC',
        'MISUMI' => 'GROC', 'OTOKI' => 'GROC', 'COLMANS' => 'GROC', 'KNOOR' => 'GROC',
        'SHIMOSHIMA' => 'GROC', 'LAOJEE' => 'GROC', 'VIMAL' => 'GROC', 'SUNRASA' => 'GROC',
        'RAYIN' => 'GROC', 'ORETO' => 'GROC', 'IMORICH' => 'GROC', 'NUTRILINE' => 'GROC',
        'DUMDUM' => 'GROC', 'PANDA' => 'GROC', 'FREELAN' => 'GROC', 'TIARA' => 'GROC',
        'EVON' => 'GROC', 'CAVADI' => 'GROC', 'CHAMINDA' => 'GROC', 'SAMMANA' => 'GROC',
        'RANASH' => 'GROC', 'HAMESH' => 'GROC', 'ASIRI' => 'GROC', 'DAILY' => 'GROC',
        'MOTHER' => 'GROC', 'BRUM STICK' => 'GROC', 'MAYA' => 'GROC', 'ALLI' => 'GROC',
        'LAKMUTHU' => 'GROC', 'LAKSHMI' => 'GROC', 'DELMA' => 'GROC', 'RANKAATTA' => 'GROC',
        'MORAWAKKA' => 'GROC', 'KEELLS' => 'GROC', 'SASI DISRTIBUTOR' => 'GROC',
        'PRIMA KOTHTHUMEE' => 'GROC', 'AMRITHA FOOD' => 'GROC', 'BEEM' => 'GROC',
        'KTW' => 'GROC', 'Mg Group' => 'GROC', 'RASHMI' => 'GROC', 'PARAKRAMA' => 'GROC',
        'PREMIER' => 'GROC', 'PRIME' => 'GROC', 'RAINERS' => 'GROC', 'ROZA' => 'GROC',
        'DUMINDU' => 'GROC', 'DELMAX' => 'GROC', 'DREAM' => 'GROC', 'KELLOGGI' => 'GROC',

        // Household / hardware
        'NELCO' => 'HOUSE', 'ORANGE' => 'HOUSE', 'MADES ELECTRICITY' => 'HOUSE',
        'DASUN LIGHT' => 'HOUSE', 'VISAKA' => 'HOUSE', 'DCL' => 'HOUSE',
        'JUPITER TRADING LANK' => 'HOUSE', 'LPR' => 'HOUSE', 'CHINA' => 'HOUSE',
        'TUKTUK' => 'HOUSE', 'LS PRODUCT' => 'HOUSE', 'FUJI' => 'HOUSE', 'PG' => 'HOUSE',
        'TGM' => 'HOUSE', 'MACO' => 'GROC', 'GODREG' => 'HOME', 'BLACK KNIGHT' => 'HOUSE', 'BIC' => 'HOUSE',
    ];

    /**
     * Source groups that are distributors, buying houses or catch-all bins
     * rather than brands. Products in these keep their "Source Group"
     * attribute but are not given a misleading "Brand".
     *
     * @var array<int, string>
     */
    public const NON_BRAND_GROUPS = [
        'PBI', 'PBI PACKING', 'GENERAL', 'COLOMBO', 'IMPORT', 'SWEETS', 'FANCY', 'KEELLS',
        'CASH -1', 'MY FRESH', 'HERBAL', 'GLUCOSE', 'SEA FISH', 'TOP FISH', 'SOUTHERN FISH',
        'KARAVALA', 'BABY ITEMS', 'CAN -ITEMS', 'UNGROUPED', 'Mg Group', 'SASI DISRTIBUTOR',
        'JUPITER TRADING LANK', 'RASHIKA TRADING (PVT) LTD', 'BIC SHANKAR & BROTHERS',
        'DELMEGE', 'IMPORT', 'CHINA', 'LS PRODUCT', 'KUGAN-PASSARA',
    ];

    /**
     * Workbook unit => unit_of_measures.code.
     *
     * NOS is the source system's "numbers", i.e. a piece, and BOT / PKT /
     * Dozen / UNITE / N.A. are all sold across the counter as one item, so
     * they all become EACH. Only genuinely divisible units stay divisible.
     *
     * @var array<string, string>
     */
    public const UNIT_MAP = [
        'NOS' => 'EACH',
        'N.A.' => 'EACH',
        'UNITE' => 'EACH',
        'PCS.' => 'EACH',
        'PKT' => 'EACH',
        'BOT' => 'EACH',
        'DOZEN' => 'EACH',
        'KG' => 'KG',
        'KGS.' => 'KG',
        'METRE' => 'MTR',
        'LTR' => 'LTR',
        'L' => 'LTR',
    ];

    /**
     * Uppercase, collapse every non-alphanumeric run to one space, and pad
     * with a space at each end so a keyword can assert a word boundary by
     * simply including one. See the note on {@see RULES}.
     */
    public static function normalise(string $name): string
    {
        $upper = mb_strtoupper($name);

        return ' '.trim((string) preg_replace('/[^A-Z0-9]+/', ' ', $upper)).' ';
    }

    /**
     * Classify one product name.
     *
     * @return array{0:string, 1:string} [main sort_code, sub sort_code]
     */
    public static function classify(string $name, string $group): array
    {
        $haystack = self::normalise($name);

        foreach (self::RULES as [$main, $sub, $keywords]) {
            foreach ($keywords as $keyword) {
                if (str_contains($haystack, $keyword)) {
                    return [$main, $sub];
                }
            }
        }

        $main = self::GROUP_FALLBACK[$group] ?? null;

        if ($main !== null) {
            return [$main, array_key_first(self::SUBCATEGORIES[$main])];
        }

        return self::FALLBACK;
    }

    /** Workbook unit string => unit_of_measures.code, defaulting to EACH. */
    public static function unitCode(?string $unit): string
    {
        return self::UNIT_MAP[mb_strtoupper(trim((string) $unit))] ?? 'EACH';
    }

    /** Is this source group a real brand, or a distributor / catch-all bin? */
    public static function isBrand(string $group): bool
    {
        return ! in_array($group, self::NON_BRAND_GROUPS, true);
    }
}

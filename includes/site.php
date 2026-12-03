<?php
/**
 * Public one-page website (index.php) and its manager (admin/site/index.php).
 *
 * Everything the website shows lives in ONE settings row, `site_content` (JSON). site_content() merges it over
 * site_defaults(), so a fresh shop gets a complete, good-looking page and any field the admin never touched keeps
 * its default. Shop name, logo, phone, email, address and GSTIN are NOT stored here — they always come from
 * Settings → Company, so the website and the bills can never disagree.
 *
 * Images: a value is a path relative to the app folder — the built-in artwork in assets/site/img/*.svg, or an upload
 * in assets/uploads/site/ (re-encoded to WEBP by site_save_image(); never served as uploaded).
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

const SITE_UPLOAD_DIR = UPLOADS_REL . '/site';
const SITE_ART_DIR    = 'assets/site/img';

/** Sections of the page in their default order: key => [admin label, icon]. */
const SITE_SECTIONS = [
    'hero'         => ['Hero banner',        'bi-stars'],
    'stats'        => ['Numbers strip',      'bi-123'],
    'products'     => ['Products',           'bi-box-seam'],
    'services'     => ['Why choose us',      'bi-patch-check'],
    'brands'       => ['Brands',             'bi-award'],
    'about'        => ['About the shop',     'bi-shop'],
    'gallery'      => ['Gallery',            'bi-images'],
    'testimonials' => ['Customer reviews',   'bi-chat-quote'],
    'cta'          => ['Call-to-action band','bi-megaphone'],
    'contact'      => ['Contact & enquiry',  'bi-geo-alt'],
];

/** Colour presets offered in the manager: name => [primary, secondary]. */
const SITE_PRESETS = [
    'Racing Orange' => ['#ff6a00', '#2563eb'],
    'Royal Blue'    => ['#2563eb', '#f59e0b'],
    'Crimson'       => ['#e11d48', '#0ea5e9'],
    'Emerald'       => ['#059669', '#f97316'],
    'Violet'        => ['#7c3aed', '#14b8a6'],
    'Gold & Steel'  => ['#d4a017', '#475569'],
];

const SITE_FONTS = ['Poppins', 'Outfit', 'Rajdhani', 'Exo 2', 'Montserrat', 'Inter'];

/** Bootstrap-icon names the admin can pick for feature cards and numbers. */
const SITE_ICONS = ['bi-patch-check', 'bi-truck', 'bi-tools', 'bi-shield-check', 'bi-lightning-charge', 'bi-cash-coin',
    'bi-clock-history', 'bi-headset', 'bi-box-seam', 'bi-award', 'bi-people', 'bi-gear-wide-connected', 'bi-speedometer2',
    'bi-star', 'bi-whatsapp', 'bi-geo-alt', 'bi-wrench-adjustable', 'bi-fuel-pump', 'bi-battery-charging', 'bi-calendar-check',
    'bi-hand-thumbs-up', 'bi-currency-rupee', 'bi-gem', 'bi-heart'];

function site_defaults(): array
{
    return match (business_type()) {
        'grocery' => site_merge(site_defaults_spares(), site_defaults_grocery()),
        'general' => site_merge(site_defaults_spares(), site_defaults_general()),
        default   => site_defaults_spares(),
    };
}

/** Website text for any business (new shops since 2026-12): neutral words and pictures. Merged over the spare-parts defaults. */
function site_defaults_general(): array
{
    $a = SITE_ART_DIR . '/';
    return [
        'theme' => ['primary' => '#2563eb', 'secondary' => '#f59e0b', 'font' => 'Poppins'],
        'seo' => ['description' => 'Quality products at fair prices — retail and wholesale, ready stock, proper GST bills and quick service. Visit, call or WhatsApp us.'],
        'hero' => [
            'badge' => 'Retail & wholesale · Fair prices',
            'title' => 'Quality products,',
            'highlight' => 'fair prices.',
            'subtitle' => 'Ready stock from trusted brands, retail and wholesale rates, and a proper bill with every sale. Walk in, call or WhatsApp us.',
            'image' => $a . 'about.svg',
            'chips' => "Ready stock\nBest rates\nProper GST bills",
        ],
        'stats' => ['items' => [
            ['value' => '{parts}+', 'label' => 'Products in stock',  'icon' => 'bi-box-seam'],
            ['value' => '{brands}+', 'label' => 'Trusted brands',    'icon' => 'bi-award'],
            ['value' => '{customers}+', 'label' => 'Happy customers', 'icon' => 'bi-people'],
            ['value' => '6 days',   'label' => 'Open every week',    'icon' => 'bi-calendar-check'],
        ]],
        'products' => [
            'kicker' => 'What we offer',
            'title' => 'Products and services',
            'subtitle' => 'Change these cards in Website → Products to show what you sell.',
            'items' => [
                ['title' => 'Ready stock',       'tag' => 'On the shelf',      'text' => 'Popular products always in stock — take them home the same day.', 'image' => $a . 'shelves.svg'],
                ['title' => 'Trusted brands',    'tag' => 'Original products', 'text' => 'Only genuine products from authorised suppliers, with warranty where it applies.', 'image' => $a . 'about.svg'],
                ['title' => 'Wholesale orders',  'tag' => 'For shops & bulk',  'text' => 'Special rates for shops, offices and bulk buyers — ask for the wholesale price.', 'image' => $a . 'shelves.svg'],
                ['title' => 'Quick billing',     'tag' => 'GST bills',         'text' => 'Fast, correct bills — GST invoice for registered businesses, sent on WhatsApp.', 'image' => $a . 'g-counter.svg'],
            ],
        ],
        'services' => [
            'kicker' => 'Why choose us',
            'title' => 'A shop you can trust',
            'subtitle' => 'Fair prices, ready stock and people who help you choose.',
            'items' => [
                ['icon' => 'bi-patch-check',      'title' => 'Genuine Products',  'text' => 'Original products from trusted brands and authorised suppliers.'],
                ['icon' => 'bi-cash-coin',        'title' => 'Best Prices',       'text' => 'Fair retail prices and special rates for wholesale buyers.'],
                ['icon' => 'bi-lightning-charge', 'title' => 'Ready Stock',       'text' => 'What you need, on the shelf — no waiting for orders.'],
                ['icon' => 'bi-headset',          'title' => 'Helpful Service',   'text' => 'Tell us what you need and we help you pick the right one.'],
                ['icon' => 'bi-truck',            'title' => 'Quick Delivery',    'text' => 'Delivery to homes, shops and offices nearby.'],
                ['icon' => 'bi-receipt',          'title' => 'Proper GST Bills',  'text' => 'Every sale with a proper bill — GST invoice for registered businesses.'],
            ],
        ],
        'brands' => ['kicker' => 'Brands we stock', 'title' => 'Trusted names', 'list' => ''],
        'about' => [
            'kicker' => 'About us',
            'title' => 'Your neighbourhood store',
            'text' => "We are a local business serving homes, shops and offices. We keep popular products in stock, give fair prices and a proper bill every time.\n\nVisit us, call us or send a WhatsApp message — we are happy to help.",
            'points' => "Retail and wholesale under one roof\nReady stock from trusted brands\nGST invoice with every sale\nUPI, cash and credit for regular customers",
            'image' => $a . 'about.svg',
            'badge_label' => 'products on our shelves',
        ],
        'gallery' => [
            'kicker' => 'Gallery',
            'title' => 'Inside our store',
            'subtitle' => 'Add your own photos in Website → Gallery.',
            'items' => [
                ['image' => $a . 'about.svg',     'caption' => 'Our shop'],
                ['image' => $a . 'shelves.svg',   'caption' => 'Well-stocked racks'],
                ['image' => $a . 'g-counter.svg', 'caption' => 'Quick, correct billing'],
            ],
        ],
        'testimonials' => [
            'kicker' => 'Reviews',
            'title' => 'What our customers say',
            'items' => [
                ['name' => 'Ramesh K.',   'place' => 'Regular customer', 'rating' => 5, 'text' => 'Good products, fair prices and the bill comes on WhatsApp. Always helpful.'],
                ['name' => 'Sri Ganesh Traders', 'place' => 'Shop owner', 'rating' => 5, 'text' => 'Wholesale rates are the best around and stock is always ready.'],
                ['name' => 'Priya S.',    'place' => 'Office buyer',     'rating' => 5, 'text' => 'Proper GST bills and quick delivery to our office. Reliable shop.'],
            ],
        ],
        'cta' => [
            'title' => 'Need something today?',
            'text' => 'Send us a message on WhatsApp — we reply with the price and keep it ready for you.',
            'button' => 'Ask on WhatsApp',
        ],
        'footer' => ['about' => 'Quality products, fair prices and a proper bill with every sale — retail and wholesale.'],
    ];
}

/** Page title when the shop typed none: "<shop> · Genuine Spare Parts" (old spares), "· Wholesale & Retail Grocery" (old grocery), "· <tagline>" (any business). */
function site_default_title(): string
{
    $tag = trim((string) setting('company_tagline', ''));
    return company_name() . ['grocery' => ' · Wholesale & Retail Grocery', 'spares' => ' · Genuine Spare Parts', 'general' => $tag !== '' ? ' · ' . $tag : ''][business_type()];
}

/** First words of a WhatsApp message from the website (old spares / grocery setups keep theirs). */
function site_wa_hello(): string
{
    return ['grocery' => 'Hi, I would like to order groceries.', 'spares' => 'Hi, I need a spare part.', 'general' => 'Hi, I have an enquiry.'][business_type()];
}

/** Website text and pictures for a grocery shop (wholesale + retail; no vegetables). Merged over the spare-parts defaults. */
function site_defaults_grocery(): array
{
    $a = SITE_ART_DIR . '/';
    return [
        'theme' => ['primary' => '#16a34a', 'secondary' => '#d97706', 'font' => 'Poppins'],
        'seo' => ['description' => 'Wholesale and retail groceries — rice, dal, oil, masala, spices, tea, snacks and household items. Best rates for shops, proper GST bills, home and shop delivery.'],
        'hero' => [
            'badge' => 'Wholesale & retail · Best rates',
            'title' => 'Everything for your',
            'highlight' => 'kitchen & shop.',
            'subtitle' => 'Rice, dal, edible oil, masala, spices, tea, snacks and household items — in every pack size from 50 GM to 50 KG. Shops get wholesale rates. Walk in, call or WhatsApp your list.',
            'chips' => "Wholesale rates for shops
All pack sizes
Door delivery",
        ],
        'stats' => ['items' => [
            ['value' => '{parts}+', 'label' => 'Products & pack sizes', 'icon' => 'bi-basket2'],
            ['value' => '{brands}+', 'label' => 'Trusted brands',       'icon' => 'bi-award'],
            ['value' => '{customers}+', 'label' => 'Shops & families',  'icon' => 'bi-people'],
            ['value' => '7 days',   'label' => 'Open every week',       'icon' => 'bi-calendar-check'],
        ]],
        'products' => [
            'kicker' => 'What we sell',
            'title' => 'Groceries for home and shop',
            'subtitle' => 'Packed and loose, retail and wholesale — the same good quality every time.',
            'items' => [
                ['title' => 'Rice & Grains',      'tag' => 'Ponni · Basmati · Idli rice', 'text' => 'Raw rice, boiled rice, basmati and idli rice in 1 KG to 25 KG bags, plus wheat and millets.', 'image' => $a . 'g-rice.svg'],
                ['title' => 'Dal & Pulses',       'tag' => 'Toor · Urad · Moong',         'text' => 'Toor dal, urad dal, moong, channa, rajma and more — clean, sorted and fresh.', 'image' => $a . 'g-dal.svg'],
                ['title' => 'Edible Oil & Ghee',  'tag' => 'Groundnut · Gingelly · Sunflower', 'text' => 'Cooking oils in pouches, bottles and tins, ghee and vanaspati.', 'image' => $a . 'g-oil.svg'],
                ['title' => 'Masala Powders',     'tag' => 'Turmeric · Chilli · Coriander', 'text' => 'Turmeric, chilli, coriander, sambar and chicken masala in 20 GM to 1 KG packs.', 'image' => $a . 'g-masala.svg'],
                ['title' => 'Whole Spices',       'tag' => 'Pepper · Jeera · Cardamom',   'text' => 'Pepper, cumin, mustard, cardamom, cloves, cinnamon and all whole spices.', 'image' => $a . 'g-spices.svg'],
                ['title' => 'Tea & Coffee',       'tag' => 'Dust · Leaf · Filter coffee', 'text' => 'Tea dust, leaf tea and filter coffee powder from the brands you like.', 'image' => $a . 'g-tea.svg'],
                ['title' => 'Snacks & Biscuits',  'tag' => 'Biscuits · Chips · Mixture',  'text' => 'Biscuits, chips, mixture, sweets and noodles — wholesale cartons for shops.', 'image' => $a . 'g-snacks.svg'],
                ['title' => 'Soaps & Household',  'tag' => 'Soap · Detergent · Cleaners', 'text' => 'Bath soaps, detergent powder, dishwash, cleaners and pooja items.', 'image' => $a . 'g-soap.svg'],
            ],
        ],
        'services' => [
            'kicker' => 'Why choose us',
            'title' => 'The grocery shop shops buy from',
            'subtitle' => 'Fair weight, fair price and stock you can count on.',
            'items' => [
                ['icon' => 'bi-cash-coin',        'title' => 'Wholesale Rates',     'text' => 'Special rates for shops, hotels and bulk buyers — ask for the wholesale price.'],
                ['icon' => 'bi-box-seam',         'title' => 'Every Pack Size',     'text' => 'From 20 GM sachets to 50 KG bags — buy just what you need.'],
                ['icon' => 'bi-patch-check',      'title' => 'Fresh Stock',         'text' => 'Fast-moving stock, checked for expiry and packed clean.'],
                ['icon' => 'bi-gift',             'title' => 'Offers',              'text' => 'Buy more, get more — regular 10 + 1 offers on popular items.'],
                ['icon' => 'bi-truck',            'title' => 'Door Delivery',       'text' => 'Send your list on WhatsApp — we deliver to homes and shops nearby.'],
                ['icon' => 'bi-receipt',          'title' => 'Proper GST Bills',    'text' => 'Every sale with a proper bill — GST invoice for registered shops.'],
            ],
        ],
        'brands' => [
            'kicker' => 'Brands we stock',
            'title' => 'Trusted names in every kitchen',
            'list' => "Aachi
Sakthi
Idhayam
Gold Winner
Aashirvaad
Tata
Bru
3 Roses
Britannia
Parle
Sunfeast
Surf Excel",
        ],
        'about' => [
            'kicker' => 'About us',
            'title' => 'Your neighbourhood grocery wholesaler',
            'text' => "We are a family-run grocery shop serving homes, small shops, hotels and canteens. Our shelves carry rice, dal, oil, masala, spices, snacks and household goods in every pack size.

Whether you need one packet or a full shop order, we give you the right weight, the right price and a proper bill every time.",
            'points' => "Retail and wholesale under one roof
All pack sizes, packed and loose
GST invoice with every sale
UPI, cash and credit for regular shops",
            'image' => $a . 'g-about.svg',
            'badge_label' => 'products on our shelves',
        ],
        'gallery' => [
            'kicker' => 'Gallery',
            'title' => 'Inside our store',
            'subtitle' => 'Neat racks, clean packing and quick billing.',
            'items' => [
                ['image' => $a . 'g-shelves.svg',   'caption' => 'Well-stocked racks'],
                ['image' => $a . 'g-rice.svg',      'caption' => 'Rice in every bag size'],
                ['image' => $a . 'g-spices.svg',    'caption' => 'Whole spices'],
                ['image' => $a . 'g-dryfruits.svg', 'caption' => 'Dry fruits & nuts'],
                ['image' => $a . 'g-oil.svg',       'caption' => 'Oils & ghee'],
                ['image' => $a . 'g-counter.svg',   'caption' => 'Quick, correct billing'],
            ],
        ],
        'testimonials' => [
            'kicker' => 'Reviews',
            'title' => 'What our customers say',
            'items' => [
                ['name' => 'Selvam Stores', 'place' => 'Shop owner',       'rating' => 5, 'text' => 'Wholesale rates are the best around, and the 10 + 1 offers help my margin. Bills are always correct.'],
                ['name' => 'Lakshmi R.',    'place' => 'Home customer',    'rating' => 5, 'text' => 'Fresh masala and good rice every month. I send my list on WhatsApp and it comes home.'],
                ['name' => 'Annapoorna Mess', 'place' => 'Hotel',          'rating' => 5, 'text' => 'Oil, dal and rice in big bags with proper GST bills. Reliable shop for our kitchen.'],
            ],
        ],
        'cta' => [
            'title' => 'Send us your grocery list',
            'text' => 'Type your list or send a photo on WhatsApp — we reply with the total and keep it packed for you.',
            'button' => 'Order on WhatsApp',
        ],
        'contact' => ['hours' => "Mon – Sat: 7:00 AM – 9:30 PM
Sunday: 7:00 AM – 1:00 PM"],
        'footer' => ['about' => 'Wholesale and retail groceries — rice, dal, oil, masala, spices and household needs, with fair weight and honest prices.'],
    ];
}

/** Website text and pictures for a spare parts shop. */
function site_defaults_spares(): array
{
    $a = SITE_ART_DIR . '/';
    return [
        'theme' => [
            'mode' => 'auto',          // light | dark | auto (follows the visitor's phone/computer)
            'toggle' => 1,             // visitors may switch light/dark
            'primary' => '#ff6a00',
            'secondary' => '#2563eb',
            'font' => 'Poppins',
            'radius' => 18,
            'animations' => 1,
        ],
        'seo' => [
            'title' => '',             // empty = "<shop name> · Genuine Spare Parts" (grocery: "· Wholesale & Retail Grocery"; any business: "· <tagline>")
            'description' => 'Genuine two-wheeler, car and commercial-vehicle spare parts, lubricants, filters, batteries and accessories — at the right price, ready on the shelf.',
        ],
        'sections' => array_map(fn() => ['on' => 1], SITE_SECTIONS),
        'order' => array_keys(SITE_SECTIONS),
        'hero' => [
            'badge' => 'Genuine parts · Trusted since years',
            'title' => 'Every part your',
            'highlight' => 'vehicle needs.',
            'subtitle' => 'Engine, brakes, electricals, filters, lubricants and more — genuine spares from top brands, on the shelf and ready to fit. Walk in, call or WhatsApp us.',
            'btn1' => 'Call now',
            'btn2' => 'WhatsApp us',
            'image' => '',             // empty = animated built-in artwork
            'chips' => "Genuine parts\nBest dealer prices\nFast doorstep delivery",
        ],
        'stats' => [
            'items' => [
                ['value' => '{parts}+', 'label' => 'Parts in stock',     'icon' => 'bi-box-seam'],
                ['value' => '{brands}+', 'label' => 'Trusted brands',    'icon' => 'bi-award'],
                ['value' => '1000+',    'label' => 'Happy customers',    'icon' => 'bi-people'],
                ['value' => '7 days',   'label' => 'Open every week',    'icon' => 'bi-calendar-check'],
            ],
        ],
        'products' => [
            'kicker' => 'What we sell',
            'title' => 'Spare parts for every ride',
            'subtitle' => 'From daily commuters to heavy commercial vehicles — find the right part, the first time.',
            'items' => [
                ['title' => 'Engine Parts',      'tag' => 'Pistons · Rings · Gaskets', 'text' => 'Pistons, rings, valves, gasket kits, timing parts and complete engine overhaul kits.', 'image' => $a . 'engine.svg'],
                ['title' => 'Brakes & Clutch',   'tag' => 'Stop safe',                 'text' => 'Brake shoes, pads, discs, cables and clutch plates for sure, smooth stopping.', 'image' => $a . 'brakes.svg'],
                ['title' => 'Electricals',       'tag' => 'Spark · Wiring · CDI',      'text' => 'Spark plugs, CDI units, relays, switches, horns and wiring harnesses.', 'image' => $a . 'electrical.svg'],
                ['title' => 'Batteries',         'tag' => 'Warranty backed',           'text' => 'Long-life batteries for bikes, cars and tractors with genuine warranty.', 'image' => $a . 'battery.svg'],
                ['title' => 'Oils & Lubricants', 'tag' => 'Engine · Gear · Grease',    'text' => 'Engine oils, gear oils, coolants and greases from the brands mechanics trust.', 'image' => $a . 'lubricants.svg'],
                ['title' => 'Filters',           'tag' => 'Oil · Air · Fuel',          'text' => 'Oil, air and fuel filters for two-wheelers, LCV and HCV — keep engines clean.', 'image' => $a . 'filters.svg'],
                ['title' => 'Bearings',          'tag' => 'Wheel · Engine',            'text' => 'Ball and roller bearings, wheel bearing kits and seals for a smooth, silent ride.', 'image' => $a . 'bearings.svg'],
                ['title' => 'Suspension',        'tag' => 'Shocks · Bushes',           'text' => 'Shock absorbers, fork parts, bushes and steering parts for a comfortable ride.', 'image' => $a . 'suspension.svg'],
            ],
        ],
        'services' => [
            'kicker' => 'Why choose us',
            'title' => 'The parts shop mechanics recommend',
            'subtitle' => 'Honest prices, genuine stock and people who know their parts.',
            'items' => [
                ['icon' => 'bi-patch-check',      'title' => '100% Genuine',        'text' => 'Only original and OEM-grade parts from authorised distributors.'],
                ['icon' => 'bi-cash-coin',        'title' => 'Best Prices',         'text' => 'Fair retail prices and special rates for dealers and garages.'],
                ['icon' => 'bi-lightning-charge', 'title' => 'Ready Stock',         'text' => 'Thousands of parts on the shelf — no waiting for orders.'],
                ['icon' => 'bi-tools',            'title' => 'Expert Advice',       'text' => 'Tell us your vehicle and we find the exact matching part.'],
                ['icon' => 'bi-truck',            'title' => 'Quick Delivery',      'text' => 'Fast delivery to garages and workshops around town.'],
                ['icon' => 'bi-receipt',          'title' => 'Proper GST Bills',    'text' => 'Every sale with a proper GST invoice for your accounts.'],
            ],
        ],
        'brands' => [
            'kicker' => 'Brands we stock',
            'title' => 'Trusted names, genuine parts',
            'list' => "TVS\nMahindra\nCastrol\nSKF\nGreaves\nElofic\nVeedol\nTata\nMack\nNexton\nBosch\nMinda",
        ],
        'about' => [
            'kicker' => 'About us',
            'title' => 'Your neighbourhood spare parts experts',
            'text' => "We are a family-run auto spares shop serving riders, drivers, mechanics and fleet owners. Our counter is stocked with genuine parts for two-wheelers, cars, tractors and commercial vehicles.\n\nWhether you need one spark plug or a full engine kit, we help you pick the right part at the right price — with a proper bill every time.",
            'points' => "Genuine parts from authorised distributors\nSpecial dealer and garage pricing\nGST invoice with every sale\nUPI, cash and credit for regular customers",
            'image' => $a . 'about.svg',
            'badge_value' => '{parts}+',
            'badge_label' => 'parts on our shelves',
        ],
        'gallery' => [
            'kicker' => 'Gallery',
            'title' => 'Inside our store',
            'subtitle' => 'A look at the racks, the parts and the work we love.',
            'items' => [
                ['image' => $a . 'shelves.svg',   'caption' => 'Well-stocked racks'],
                ['image' => $a . 'wheel.svg',     'caption' => 'Wheels & tyres'],
                ['image' => $a . 'gears.svg',     'caption' => 'Transmission parts'],
                ['image' => $a . 'headlight.svg', 'caption' => 'Lighting'],
                ['image' => $a . 'chain.svg',     'caption' => 'Chain & sprocket kits'],
                ['image' => $a . 'tools.svg',     'caption' => 'Workshop support'],
            ],
        ],
        'testimonials' => [
            'kicker' => 'Reviews',
            'title' => 'What our customers say',
            'items' => [
                ['name' => 'Murugan',    'place' => 'Mechanic, Tenkasi', 'rating' => 5, 'text' => 'Every part I need is available here. Genuine stock and the dealer price helps my garage a lot.'],
                ['name' => 'Karthik S.', 'place' => 'Bike owner',        'rating' => 5, 'text' => 'They found the exact brake shoe for my old bike in two minutes. Very helpful people.'],
                ['name' => 'Selvi Transports', 'place' => 'Fleet owner', 'rating' => 5, 'text' => 'Filters and oils for our lorries always in stock, with proper GST bills. Reliable shop.'],
            ],
        ],
        'cta' => [
            'title' => 'Need a part today?',
            'text' => 'Send us the part name or a photo on WhatsApp — we check stock and reply with the price right away.',
            'button' => 'Ask on WhatsApp',
        ],
        'contact' => [
            'kicker' => 'Visit us',
            'title' => 'Come to the shop or send an enquiry',
            'hours' => "Mon – Sat: 9:00 AM – 9:00 PM\nSunday: 9:00 AM – 1:00 PM",
            'whatsapp' => '',          // empty = company phone
            'map' => 1,
            'map_query' => '',         // empty = company address
            'show_gstin' => 1,
            'form' => 1,               // enquiry form (sends to WhatsApp)
        ],
        'footer' => [
            'about' => 'Genuine spare parts, lubricants and accessories for every vehicle — with honest prices and expert help.',
            'login_link' => 1,
        ],
    ];
}

/** Deep merge: values from $over win; lists (items) from $over replace the default list entirely. */
function site_merge(array $base, array $over): array
{
    foreach ($over as $k => $v) {
        if (is_array($v) && isset($base[$k]) && is_array($base[$k]) && !array_is_list($v) && !array_is_list($base[$k])) {
            $base[$k] = site_merge($base[$k], $v);
        } else {
            $base[$k] = $v;
        }
    }
    return $base;
}

/** The website content: saved values over the defaults. */
function site_content(): array
{
    static $c = null;
    if ($c === null) {
        $saved = json_decode((string) setting('site_content', ''), true);
        $c = site_merge(site_defaults(), is_array($saved) ? $saved : []);
        // section order: keep known sections, add any new ones at the end
        $order = array_values(array_filter((array) $c['order'], fn($k) => isset(SITE_SECTIONS[$k])));
        foreach (array_keys(SITE_SECTIONS) as $k) if (!in_array($k, $order, true)) $order[] = $k;
        $c['order'] = $order;
    }
    return $c;
}

/** Save one part of the content (e.g. 'hero') and keep the rest. */
function site_save(string $part, $value): void
{
    $saved = json_decode((string) setting('site_content', ''), true);
    if (!is_array($saved)) $saved = [];
    $saved[$part] = $value;
    save_setting('site_content', json_encode($saved, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/** Forget the saved value of a part (back to the default). */
function site_reset(string $part): void
{
    $saved = json_decode((string) setting('site_content', ''), true);
    if (!is_array($saved)) return;
    unset($saved[$part]);
    save_setting('site_content', json_encode($saved, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/** Is this a path we serve as a website image (built-in artwork or a site upload)? Blocks anything else. */
function site_image_ok(string $rel): bool
{
    if ($rel === '' || str_contains($rel, '..')) return false;
    $ok = str_starts_with($rel, SITE_ART_DIR . '/') || str_starts_with($rel, SITE_UPLOAD_DIR . '/');
    return $ok && preg_match('/\.(svg|webp|png|jpe?g|gif)$/i', $rel) && is_file(APP_ROOT . '/' . $rel);
}

/** Public URL of a website image (cache-busted), or '' when missing. */
function site_img(?string $rel): string
{
    $rel = (string) $rel;
    return site_image_ok($rel) ? url($rel) . '?v=' . filemtime(APP_ROOT . '/' . $rel) : '';
}

/** Built-in artwork files the admin can pick from (relative paths). */
function site_builtin_images(): array
{
    $out = [];
    foreach (glob(APP_ROOT . '/' . SITE_ART_DIR . '/*.svg') ?: [] as $f) $out[] = SITE_ART_DIR . '/' . basename($f);
    sort($out);
    return $out;
}

/**
 * Save an uploaded picture for the website: checked with getimagesize, re-encoded with GD to WEBP (strips anything
 * that is not the picture), scaled to at most $maxPx. Returns [relative path, null] or [null, error].
 */
function site_save_image(array $up, int $maxPx = 1600): array
{
    if (($up['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return [null, null];
    if (($up['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'] ?? '')) return [null, 'upload failed (code ' . (int) ($up['error'] ?? 0) . ')'];
    if ($up['size'] > 8 * 1024 * 1024) return [null, 'picture is over 8 MB'];
    $info = @getimagesize($up['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) return [null, 'use a JPG, PNG, WEBP or GIF picture'];
    $src = @imagecreatefromstring(file_get_contents($up['tmp_name']));
    if (!$src) return [null, 'that file is not a readable picture'];
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {          // phone photos: honour rotation
        $o = (int) (@exif_read_data($up['tmp_name'])['Orientation'] ?? 1);
        if ($o === 3) $src = imagerotate($src, 180, 0); elseif ($o === 6) $src = imagerotate($src, -90, 0); elseif ($o === 8) $src = imagerotate($src, 90, 0);
    }
    [$w, $h] = [imagesx($src), imagesy($src)];
    $k = min(1, $maxPx / max($w, $h));
    $nw = max(1, (int) round($w * $k)); $nh = max(1, (int) round($h * $k));
    $dst = imagecreatetruecolor($nw, $nh);
    imagealphablending($dst, false); imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    $dir = APP_ROOT . '/' . SITE_UPLOAD_DIR;
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return [null, 'could not create ' . SITE_UPLOAD_DIR . ' (is assets/uploads writable?)'];
    $rel = SITE_UPLOAD_DIR . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.webp';
    if (!@imagewebp($dst, APP_ROOT . '/' . $rel, 82)) return [null, 'could not save the picture'];
    @chmod(APP_ROOT . '/' . $rel, 0644);
    return [$rel, null];
}

/** Delete uploaded site pictures that no saved content uses any more (built-in artwork is never touched). */
function site_cleanup_uploads(): int
{
    $json = (string) setting('site_content', '');
    $n = 0;
    foreach (glob(APP_ROOT . '/' . SITE_UPLOAD_DIR . '/*') ?: [] as $f) {
        $rel = SITE_UPLOAD_DIR . '/' . basename($f);
        if (!str_contains($json, $rel) && filemtime($f) < time() - 60 && @unlink($f)) $n++;
    }
    return $n;
}

/** Live numbers for {parts} {brands} {categories} {customers} {years} in stats / badges. */
function site_tokens(): array
{
    static $t = null;
    if ($t !== null) return $t;
    $round = function (int $n): string {
        if ($n >= 1000) return number_format((int) (floor($n / 100) * 100));
        if ($n >= 100) return (string) (int) (floor($n / 10) * 10);
        return (string) $n;
    };
    try {
        $parts = (int) scalar("SELECT COUNT(*) FROM items WHERE active = 1");
        $brands = (int) scalar("SELECT COUNT(DISTINCT brand) FROM items WHERE active = 1 AND brand <> ''");
        $cats = (int) scalar("SELECT COUNT(DISTINCT category) FROM items WHERE active = 1 AND category <> ''");
        $cust = (int) scalar("SELECT COUNT(*) FROM customers");
        $first = (string) scalar("SELECT MIN(invoice_date) FROM invoices");
    } catch (Throwable $e) {
        $parts = $brands = $cats = $cust = 0; $first = '';
    }
    $years = $first ? max(1, (int) date('Y') - (int) substr($first, 0, 4)) : 1;
    return $t = ['{parts}' => $round($parts), '{brands}' => $round($brands), '{categories}' => $round($cats),
                 '{customers}' => $round($cust), '{years}' => (string) $years];
}

function site_text(?string $s): string
{
    return strtr((string) $s, site_tokens());
}

/** Lines of a textarea as a clean list. */
function site_lines(?string $s): array
{
    return array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $s)), 'strlen'));
}

/** "#rrggbb" or the fallback. */
function site_color(?string $c, string $fallback): string
{
    return preg_match('/^#[0-9a-f]{6}$/i', (string) $c) ? strtolower($c) : $fallback;
}

/** "r, g, b" of a #rrggbb colour (for rgba() in CSS). */
function site_rgb(string $hex): string
{
    return implode(', ', array_map('hexdec', str_split(ltrim($hex, '#'), 2)));
}

/** Digits for wa.me / tel: from a phone number ("+91 99437 34726" → 919943734726). */
function site_phone_digits(string $phone): string
{
    $p = preg_replace('/\D+/', '', $phone);
    if (strlen($p) === 10) $p = preg_replace('/\D+/', '', (string) setting('country_code', '91')) . $p;
    return $p;
}

/** SVG path of a gear (used by the animated hero artwork). */
function site_gear_path(float $cx, float $cy, float $ro, float $ri, int $teeth): string
{
    $pts = [];
    $step = 2 * M_PI / $teeth;
    for ($i = 0; $i < $teeth; $i++) {
        foreach ([[0, $ri], [0.19, $ri], [0.27, $ro], [0.73, $ro], [0.81, $ri]] as [$f, $r]) {
            $a = ($i + $f) * $step;
            $pts[] = round($cx + $r * cos($a), 1) . ',' . round($cy + $r * sin($a), 1);
        }
    }
    return 'M' . implode(' L', $pts) . 'Z';
}

/**
 * Animated brand block: logo (3D coin turn, shape-hugging colour shadow, light sweep in the logo's shape) + shop name (colour sweep)
 * + slogan (letters rise in). Used in the website nav / footer and on the login page. Styles: assets/site/site.css.
 */
function site_brand_html(string $href = '#home', string $extraClass = '', bool $tag = true): string
{
    $logo = company_logo_url() ?: default_logo_url();
    $slogan = $tag ? __(trim((string) setting('company_tagline', ''))) : '';
    $letters = '';
    // whole characters (grapheme clusters), so Tamil vowel signs stay joined to their letter
    preg_match_all('/\X/u', $slogan, $gm);
    foreach ($gm[0] as $i => $ch) {
        $letters .= '<span style="--i:' . $i . '">' . ($ch === ' ' ? '&nbsp;' : e($ch)) . '</span>';
    }
    return '<a class="brand ' . e($extraClass) . '" href="' . e($href) . '">'
         . '<span class="logo" style="--logo:url(\'' . e($logo) . '\')"><span class="logo-in"><img src="' . e($logo) . '" alt=""><i class="shine"></i></span></span>'
         . '<span class="brand-txt"><span class="brand-name">' . e(company_name()) . '</span>'
         . ($slogan !== '' ? '<small class="brand-tag" aria-label="' . e($slogan) . '">' . $letters . '</small>' : '')
         . '</span></a>';
}

/** Website theme for a page <head>: mode (+ visitor's own choice), fonts, colour tokens. Shared by index.php and login.php. */
function site_theme_head(): string
{
    $T = site_content()['theme'];
    $p = site_color($T['primary'], '#ff6a00');
    $s = site_color($T['secondary'], '#2563eb');
    $font = in_array($T['font'], SITE_FONTS, true) ? $T['font'] : 'Poppins';
    $mode = in_array($T['mode'], ['light', 'dark', 'auto'], true) ? $T['mode'] : 'auto';
    $css = filemtime(APP_ROOT . '/assets/site/site.css');
    return '<meta name="theme-color" content="' . e($p) . '">' . "\n"
        . '<script>(function () { var mode = ' . json_encode($mode) . ', t = mode;'
        . (!empty($T['toggle']) ? ' try { t = localStorage.getItem("vsite.theme") || mode; } catch (e) {}' : '')
        . ' if (t === "auto") t = matchMedia("(prefers-color-scheme: dark)").matches ? "dark" : "light";'
        . ' document.documentElement.setAttribute("data-theme", t);'
        . (empty($T['animations']) ? ' document.documentElement.classList.add("no-anim");' : '') . ' })();</script>' . "\n"
        . '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n"
        . '<link href="https://fonts.googleapis.com/css2?family=' . e(str_replace(' ', '+', $font)) . ':wght@400;500;600;700;800&amp;display=swap" rel="stylesheet">' . "\n"
        . '<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">' . "\n"
        . '<link href="' . e(url('assets/site/site.css') . '?v=' . $css) . '" rel="stylesheet">' . "\n"
        . '<style>:root{--p:' . $p . ';--p-rgb:' . site_rgb($p) . ';--s:' . $s . ';--s-rgb:' . site_rgb($s) . ';--radius:' . max(0, min(32, (int) $T['radius'])) . 'px;'
        . '--site-font:\'' . e($font) . '\';--font:\'' . e($font) . '\',system-ui,-apple-system,\'Segoe UI\',Roboto,sans-serif}</style>' . "\n";
}

/**
 * A website picture. Built-in artwork (assets/site/img/*.svg) is drawn INLINE so its theme hooks (--ink, --ink2, --shade)
 * follow light / dark mode; ids inside are made unique per copy. Uploaded photos are a normal lazy <img>.
 */
function site_picture(?string $rel, string $alt = ''): string
{
    $rel = (string) $rel;
    if (!site_image_ok($rel)) return '';
    if (str_starts_with($rel, SITE_ART_DIR . '/') && str_ends_with($rel, '.svg')) {
        static $n = 0, $cache = [];
        $svg = $cache[$rel] ??= (string) file_get_contents(APP_ROOT . '/' . $rel);
        $px = 'a' . (++$n) . '-';
        $svg = preg_replace(['/\bid="([^"]+)"/', '/url\(#([^)]+)\)/'], ['id="' . $px . '$1"', 'url(#' . $px . '$1)'], $svg);
        return preg_replace('/<svg\b[^>]*>/', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 600 450" preserveAspectRatio="xMidYMid slice" class="art-svg" role="img" aria-label="' . e($alt) . '">', $svg, 1);
    }
    return '<img src="' . e(site_img($rel)) . '" alt="' . e($alt) . '" loading="lazy">';
}

/**
 * Every piece of website text a visitor reads, in the units it is translated in (one line of a list, one paragraph…),
 * for Settings → Language. Pictures, icons, colours, brand names, numbers-only values and contact numbers are left out.
 */
function site_texts(): array
{
    $skip = ['image', 'icon', 'mode', 'primary', 'secondary', 'font', 'radius', 'toggle', 'animations', 'order', 'sections', 'theme',
             'rating', 'list', 'map', 'whatsapp', 'login_link', 'on'];
    $lines = ['chips', 'points', 'hours'];
    $out = [];
    $walk = function ($v, $key) use (&$walk, &$out, $skip, $lines) {
        if (is_array($v)) {
            foreach ($v as $k => $x) if (!is_string($k) || !in_array($k, $skip, true)) $walk($x, is_string($k) ? $k : $key);
            return;
        }
        if (!is_string($v)) return;
        $parts = in_array($key, $lines, true) ? site_lines($v) : preg_split('/\R\s*\R/', trim($v));
        foreach ($parts as $p) {
            $p = lang_key($p);
            if ($p !== '' && preg_match('/\pL{2}/u', preg_replace('/\{\w+\}/', '', $p))) $out[$p] = true;
        }
    };
    $C = site_content();
    foreach ($C['order'] as $sec) if (!empty($C['sections'][$sec]['on']) && isset($C[$sec])) $walk($C[$sec], $sec);
    $walk(['tagline' => (string) setting('company_tagline', '')], 'tagline');   // slogan under the shop name
    $walk($C['footer'] ?? [], 'footer');
    $walk($C['seo'] ?? [], 'seo');
    return array_keys($out);
}

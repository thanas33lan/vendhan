<?php
/**
 * One software for every kind of shop (2026-12): no "grocery or spare parts" choice any more. A new shop is 'general'
 * — neutral words (Product, Item Code, Wholesale), every unit, 18 % GST — and turns on what it needs in
 * Settings → Company → Features:
 *   vehicles  vehicle numbers on customers and bills + service reminders (oil / battery / tyre)
 *   packs     one product in many pack sizes (50 GM, 1 KG …), batch-free stock per size
 *   batch     batch number and expiry date on purchase lines
 * and may rename two words (item code: Item Code / Part No. / SKU / Product Code; price: Wholesale / Dealer).
 * Shops set up before keep their old kind in settings.business_type ('spares' / 'grocery'): it only decides the
 * DEFAULT of every switch and word, so nothing changes for them until they change a switch themselves.
 */
require_once __DIR__ . '/db.php';

/** The kind a new shop is set up as (setup wizard, Billora sign-up). */
const BUSINESS_TYPES = [
    'general' => ['Any business', 'Shops, wholesalers, distributors and service businesses — products, stock, GST bills.', 'bi-shop'],
];
/** Names of the kinds older shops were set up as (Licence Customers list). */
const BUSINESS_LABELS = ['general' => 'Any business', 'spares' => 'Spare parts (old setup)', 'grocery' => 'Grocery (old setup)'];

/** 'general' (new shops), or the old 'spares' / 'grocery' of a shop set up before. No setting = an old spares copy. */
function business_type(): string
{
    $t = (string) setting('business_type', 'spares');
    return in_array($t, ['general', 'grocery'], true) ? $t : 'spares';
}

/** Old grocery setup (only for defaults: pack sizes / batch on, green, Tally bill design, 5 % GST). */
function is_grocery(): bool
{
    return business_type() === 'grocery';
}

/** Switches in Settings → Features: key => [label, help, on by default for this old kind]. */
const BIZ_FEATURES = [
    'vehicles' => ['Vehicles & service reminders', 'Vehicle numbers on customers and bills, search by vehicle number, and oil / battery / tyre service reminders on WhatsApp.', 'spares'],
    'packs'    => ['Pack sizes', 'One product in many sizes or weights (50 GM, 1 KG, 5 LTR …) — each size with its own prices and stock, on one product form.', 'grocery'],
    'batch'    => ['Batch & expiry', 'Batch number and expiry date on every purchase line (packed foods, medicines, cosmetics).', 'grocery'],
];

function feature_on(string $f): bool
{
    $v = (string) setting('feat_' . $f, '');
    if ($v === '0' || $v === '1') return $v === '1';
    return isset(BIZ_FEATURES[$f]) && business_type() === BIZ_FEATURES[$f][2];
}

/** Word choices: setting => [choice => words]. */
const BIZ_WORD_CHOICES = [
    'word_code' => [
        'item' => ['Item Code', 'Item code', 'Supplier Item Code'],
        'part' => ['Part No.', 'Part number', 'Mfr / Supplier Part No.'],
        'sku'  => ['SKU', 'SKU', 'Supplier SKU'],
        'prod' => ['Product Code', 'Product code', 'Supplier Product Code'],
    ],
    'word_dealer' => [
        'wholesale' => ['Wholesale', 'Wholesale customers', 'Wholesale Price'],
        'dealer'    => ['Dealer', 'Dealers', 'Dealer Price'],
    ],
];

/** The chosen word set ('word_code' / 'word_dealer'); default by the old kind (spares: Part No. / Dealer). */
function biz_word_choice(string $set): string
{
    $v = (string) setting($set, '');
    if (isset(BIZ_WORD_CHOICES[$set][$v])) return $v;
    return business_type() === 'spares' ? ($set === 'word_code' ? 'part' : 'dealer') : ($set === 'word_code' ? 'item' : 'wholesale');
}

/** A word on screen that a shop may name its own way. */
function biz(string $key): string
{
    $code = BIZ_WORD_CHOICES['word_code'][biz_word_choice('word_code')];
    $deal = BIZ_WORD_CHOICES['word_dealer'][biz_word_choice('word_dealer')];
    $spares = business_type() === 'spares';
    $codeWord = $code[0];
    return match ($key) {
        'dealer'       => $deal[0],
        'dealers'      => $deal[1],
        'dealer_price' => $deal[2],
        'retail'       => 'Retail',
        'code'         => $code[0],
        'code_long'    => $code[1],
        'mfr_code'     => $code[2],
        'item'         => $spares ? 'Item' : 'Product',
        'items'        => $spares ? 'Items' : 'Products',
        'stock_menu'   => $spares ? 'Stock' : 'Products & Stock',
        'shop_word'    => $spares ? 'spare parts shop' : 'shop',
        'search_hint'  => $spares && $codeWord === 'Part No.' ? 'Search part number, name, brand…' : 'Search ' . strtolower($codeWord) . ', name, brand, barcode…',
        'example_shop' => $spares ? 'e.g. Sri Murugan Auto Spares' : 'e.g. Sri Murugan Stores',
        default        => $key,
    };
}

/** Units offered on the product form. */
function biz_units(): array
{
    return match (business_type()) {
        'grocery' => ['Kg', 'Gm', 'Pkt', 'Nos', 'Ltr', 'Ml', 'Box', 'Bag', 'Bottle', 'Tin', 'Jar', 'Bundle', 'Dozen', 'Case'],
        'spares'  => ['Nos', 'Set', 'Pair', 'Litre', 'Box', 'Metre', 'Kg'],
        default   => ['Nos', 'Pcs', 'Kg', 'Gm', 'Ltr', 'Ml', 'Box', 'Pkt', 'Set', 'Pair', 'Mtr', 'Dozen', 'Bag', 'Bottle', 'Roll', 'Sqft', 'Hrs'],
    };
}

/** Unit a new product gets when none is typed. */
function biz_default_unit(): string
{
    return is_grocery() ? 'Pkt' : 'Nos';
}

/** GST % a new product starts with (old grocery setup 5 %, everyone else 18 %). */
function biz_default_gst(): float
{
    return is_grocery() ? 5.0 : 18.0;
}

/** Common pack sizes (the size boxes on the pack-size product form suggest these). */
const GROCERY_PACK_SIZES = ['20 GM', '50 GM', '100 GM', '200 GM', '250 GM', '500 GM', '1 KG', '2 KG', '5 KG', '10 KG', '25 KG', '50 KG',
                            '100 ML', '200 ML', '500 ML', '1 LTR', '2 LTR', '5 LTR', '15 LTR', 'LOOSE (per KG)'];

/** Category suggestions on the pack-size product form (packed goods). */
const GROCERY_CATEGORIES = ['Rice', 'Dal & Pulses', 'Atta, Rava & Flour', 'Edible Oil', 'Ghee & Vanaspati', 'Masala & Spices', 'Whole Spices',
                            'Sugar, Jaggery & Salt', 'Tea & Coffee', 'Dry Fruits & Nuts', 'Biscuits & Snacks', 'Noodles & Pasta',
                            'Pickles & Papad', 'Soaps & Detergents', 'Personal Care', 'Pooja Items', 'Household', 'Beverages', 'Baby Care'];

/** HSN suggestions on the pack-size product form (packed goods): code => what it is (GST %). Check with your auditor. */
const GROCERY_HSN = [
    '0910' => 'Turmeric, ginger, spices (5%)', '09103030' => 'Turmeric powder (5%)', '09042211' => 'Chilli powder (5%)',
    '09092200' => 'Coriander powder (5%)', '09109100' => 'Mixed masala (5%)', '1006' => 'Rice (0% loose / 5% branded packed)',
    '0713' => 'Dal & pulses (0% loose / 5% packed)', '1101' => 'Wheat flour / atta (0% loose / 5% packed)', '1507' => 'Soybean oil (5%)',
    '1508' => 'Groundnut oil (5%)', '1512' => 'Sunflower oil (5%)', '0405' => 'Ghee (12%)', '1701' => 'Sugar (5%)',
    '2501' => 'Salt (0%)', '0902' => 'Tea (5%)', '0901' => 'Coffee (5%)', '1905' => 'Biscuits (18%)', '1902' => 'Noodles / pasta (18%)',
    '2001' => 'Pickles (12%)', '3401' => 'Soap (18%)', '3402' => 'Detergent (18%)', '0802' => 'Dry fruits & nuts (5%/12%)',
];

/** Why goods were given free. */
const FREE_REASONS = ['Offer (buy N get free)', 'Sample', 'Festival gift', 'Goodwill / regular customer', 'Replacement', 'Promotion from company', 'Other'];

/** Why stock was thrown away. */
const WASTE_REASONS = ['Expired', 'Damaged / torn pack', 'Insects / weevils', 'Fungus / moisture', 'Rat / pest damage', 'Spilled / leaked',
                       'Weight loss (loose goods)', 'Missing / theft', 'Broken (glass / jar)', 'Other'];

/** Why goods go back to the supplier. */
const RETURN_REASONS = ['Damaged', 'Expired / near expiry', 'Wrong item sent', 'Excess quantity', 'Quality not good', 'Rate difference', 'Other'];

/** Name of a pack-size product: "50 GM Turmeric Powder" (size first, as on the shop's bills). */
function pack_item_name(string $base, ?string $size): string
{
    $base = trim(preg_replace('/\s+/', ' ', $base));
    $size = trim(preg_replace('/\s+/', ' ', (string) $size));
    return $size === '' ? $base : $size . ' ' . $base;
}

/** Quantity without trailing zeros: 10.000 -> 10, 0.250 -> 0.25 */
function qty_fmt($n): string
{
    $s = rtrim(rtrim(number_format((float) $n, 3, '.', ''), '0'), '.');
    return $s === '-0' || $s === '' ? '0' : $s;
}

/** Built-in logo (the software provider's mark) until the shop uploads its own in Settings → Company. */
function default_logo_url(): string
{
    return url('assets/img/logo-default.png');
}

/** Accent colour a browser starts with (each browser can still pick its own in the theme menu). */
function default_accent(): string
{
    return is_grocery() ? 'green' : 'blue';
}

/**
 * Settings that suit the kind of shop, written when it is chosen in the setup wizard or in Settings.
 * Only values still at the other kind's default are changed — anything the shop typed itself stays.
 */
function apply_business_defaults(string $type): void
{
    $sets = [
        'invoice_terms' => ['Goods once sold will not be taken back. Warranty as per manufacturer.',
                            'Goods once sold will not be taken back. Check the weight and packing before leaving the counter. Subject to local jurisdiction.'],
        'due_msg'       => ["Hello {name}, this is a gentle reminder from {company}. Your pending balance is Rs.{amount}. Kindly clear it at your convenience. Thank you!",
                            "Vanakkam {name}, this is a gentle reminder from {company}. Your pending balance is Rs.{amount}. Kindly clear it at your convenience. Thank you!"],
        'company_tagline' => ['', 'Wholesale & Retail Grocery'],
    ];
    [$from, $to] = $type === 'grocery' ? [0, 1] : [1, 0];   // only the old grocery setup had its own texts
    foreach ($sets as $k => $v) {
        $cur = (string) setting($k, '');
        if ($cur === '' || $cur === $v[$from]) save_setting($k, $v[$to]);
    }
    // non-GST walk-in customers are billed as "DIRECT CUSTOMERS" (day bills): make sure that customer exists
    if (!(int) scalar("SELECT id FROM customers WHERE UPPER(TRIM(name)) = 'DIRECT CUSTOMERS' LIMIT 1") && !(int) setting('direct_customer_id', 0)) {
        $id = insert('customers', ['name' => 'DIRECT CUSTOMERS', 'customer_type' => 'retail']);
        save_setting('direct_customer_id', (string) $id);
    }
}

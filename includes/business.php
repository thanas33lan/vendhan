<?php
/**
 * Kind of shop this copy of the software runs: 'spares' (auto spare parts — the original) or 'grocery'
 * (wholesale + retail grocery: rice, dal, oil, masala, packed foods … — no vegetables).
 * Chosen in the setup wizard (install.php); can be changed later in Settings → Company.
 * Everything that differs between the two (words on screen, units, default GST, website text, colours) asks here.
 */
require_once __DIR__ . '/db.php';

const BUSINESS_TYPES = [
    'grocery' => ['Grocery shop', 'Wholesale & retail groceries — rice, dal, oil, masala, packed foods. One product in many pack sizes.', 'bi-basket2-fill'],
    'spares'  => ['Spare parts shop', 'Auto spare parts — part numbers, dealer prices, vehicle service reminders.', 'bi-gear-wide-connected'],
];

function business_type(): string
{
    return setting('business_type', 'spares') === 'grocery' ? 'grocery' : 'spares';
}

function is_grocery(): bool
{
    return business_type() === 'grocery';
}

/** A word on screen that differs between a grocery and a spare-parts shop. */
function biz(string $key): string
{
    static $words = [
        //  key            grocery                  spares
        'dealer'       => ['Wholesale',            'Dealer'],
        'dealers'      => ['Wholesale customers',  'Dealers'],
        'dealer_price' => ['Wholesale Price',      'Dealer Price'],
        'retail'       => ['Retail',               'Retail'],
        'code'         => ['Item Code',            'Part No.'],
        'code_long'    => ['Item code',            'Part number'],
        'mfr_code'     => ['Supplier Item Code',   'Mfr / Supplier Part No.'],
        'item'         => ['Product',              'Item'],
        'items'        => ['Products',             'Items'],
        'stock_menu'   => ['Products & Stock',     'Stock'],
        'shop_word'    => ['grocery shop',         'spare parts shop'],
        'search_hint'  => ['Search product name, brand, barcode, item code…', 'Search part number, name, brand…'],
        'example_shop' => ['e.g. Sri Murugan Stores', 'e.g. Sri Murugan Auto Spares'],
    ];
    $w = $words[$key] ?? [$key, $key];
    return is_grocery() ? $w[0] : $w[1];
}

/** Units offered on the product form. */
function biz_units(): array
{
    return is_grocery()
        ? ['Kg', 'Gm', 'Pkt', 'Nos', 'Ltr', 'Ml', 'Box', 'Bag', 'Bottle', 'Tin', 'Jar', 'Bundle', 'Dozen', 'Case']
        : ['Nos', 'Set', 'Pair', 'Litre', 'Box', 'Metre', 'Kg'];
}

/** GST % a new product starts with (most packed groceries and spices are 5 %; spare parts 18 %). */
function biz_default_gst(): float
{
    return is_grocery() ? 5.0 : 18.0;
}

/** Common grocery pack sizes (the size boxes on the product form suggest these). */
const GROCERY_PACK_SIZES = ['20 GM', '50 GM', '100 GM', '200 GM', '250 GM', '500 GM', '1 KG', '2 KG', '5 KG', '10 KG', '25 KG', '50 KG',
                            '100 ML', '200 ML', '500 ML', '1 LTR', '2 LTR', '5 LTR', '15 LTR', 'LOOSE (per KG)'];

/** Starter categories for a new grocery shop (shown as suggestions; not vegetables). */
const GROCERY_CATEGORIES = ['Rice', 'Dal & Pulses', 'Atta, Rava & Flour', 'Edible Oil', 'Ghee & Vanaspati', 'Masala & Spices', 'Whole Spices',
                            'Sugar, Jaggery & Salt', 'Tea & Coffee', 'Dry Fruits & Nuts', 'Biscuits & Snacks', 'Noodles & Pasta',
                            'Pickles & Papad', 'Soaps & Detergents', 'Personal Care', 'Pooja Items', 'Household', 'Beverages', 'Baby Care'];

/** HSN codes most used in a grocery shop: code => what it is (GST %). Suggestions only — check with your auditor. */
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
    [$from, $to] = $type === 'grocery' ? [0, 1] : [1, 0];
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

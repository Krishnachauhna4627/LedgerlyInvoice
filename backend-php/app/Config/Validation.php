<?php

namespace Config;

use App\Models\BankAccountModel;
use App\Validation\LedgerlyRules;
use CodeIgniter\Config\BaseConfig;
use CodeIgniter\Validation\StrictRules\CreditCardRules;
use CodeIgniter\Validation\StrictRules\FileRules;
use CodeIgniter\Validation\StrictRules\FormatRules;
use CodeIgniter\Validation\StrictRules\Rules;

class Validation extends BaseConfig
{
    // --------------------------------------------------------------------
    // Setup
    // --------------------------------------------------------------------

    /**
     * Stores the classes that contain the
     * rules that are available.
     *
     * @var list<string>
     */
    public array $ruleSets = [
        Rules::class,
        FormatRules::class,
        FileRules::class,
        CreditCardRules::class,
        LedgerlyRules::class,
    ];

    /**
     * Specifies the views that are used to display the
     * errors.
     *
     * @var array<string, string>
     */
    public array $templates = [
        'list'   => 'CodeIgniter\Validation\Views\list',
        'single' => 'CodeIgniter\Validation\Views\single',
    ];

    // --------------------------------------------------------------------
    // Rules
    // --------------------------------------------------------------------

    // --------------------------------------------------------------------
    // Auth (same rules and messages as backend/src/modules/auth/auth.validation.js)
    // --------------------------------------------------------------------
    // Values are trimmed / lowercased by the controller before these run.
    // "string" comes first so a missing or non-text value gets the "is required" message.

    /**
     * @var array<string, array<string, mixed>>
     */
    public array $login = [
        'login' => [
            'rules'  => ['string', 'required'],
            'errors' => [
                'string'   => 'Username or email is required.',
                'required' => 'Username or email is required.',
            ],
        ],
        'password' => [
            'rules'  => ['string', 'min_length[1]'],
            'errors' => [
                'string'     => 'Password is required.',
                'min_length' => 'Password is required.',
            ],
        ],
    ];

    /**
     * @var array<string, array<string, mixed>>
     */
    public array $forgotPassword = [
        'email' => self::EMAIL,
    ];

    /**
     * New password from a "Forgot password" link.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $passwordReset = [
        'token' => [
            'rules'  => ['string', 'required', 'max_length[128]'],
            'errors' => [
                'string'     => 'This reset link is invalid or has expired. Please ask for a new one.',
                'required'   => 'This reset link is invalid or has expired. Please ask for a new one.',
                'max_length' => 'This reset link is invalid or has expired. Please ask for a new one.',
            ],
        ],
        'password' => [
            'rules'  => self::NEW_PASSWORD_RULES,
            'errors' => [
                'string'     => 'Password is required.',
                'min_length' => 'Password must be at least 8 characters.',
                'max_length' => 'Password is too long.',
            ] + self::NEW_PASSWORD_ERRORS,
        ],
    ];

    /**
     * The logged-in user's own details (Edit profile).
     *
     * @var array<string, array<string, mixed>>
     */
    public array $profile = self::PROFILE;

    // POST api/auth/me/email-code: the address to verify.
    public array $emailCode = ['email' => self::EMAIL];

    /**
     * @var array<string, array<string, mixed>>
     */
    /**
     * Sign-up step 1 (email a code): the sign-up form without the code. Set in the constructor.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $signupDetails = [];

    public array $signup = self::PROFILE + [
        'company' => [
            'rules'  => ['string', 'required', 'visible', 'max_length[150]', 'single_line'],
            'errors' => [
                'string'      => 'Company name is required.',
                'required'    => 'Company name is required.',
                'visible'     => 'Company name is required.',
                'max_length'  => 'Company name is too long.',
                'single_line' => "Company name can't contain line breaks or hidden characters.",
            ],
        ],
        'password' => [
            'rules'  => self::NEW_PASSWORD_RULES,
            'errors' => [
                'string'     => 'Password is required.',
                'min_length' => 'Password must be at least 8 characters.',
                'max_length' => 'Password is too long.',
            ] + self::NEW_PASSWORD_ERRORS,
        ],
    ];

    /**
     * @var array<string, array<string, mixed>>
     */
    public array $passwordChange = [
        'currentPassword' => [
            'rules'  => ['string', 'min_length[1]'],
            'errors' => [
                'string'     => 'Current password is required.',
                'min_length' => 'Current password is required.',
            ],
        ],
        // bcrypt only uses the first 72 bytes.
        'newPassword' => [
            'rules'  => self::NEW_PASSWORD_RULES,
            'errors' => [
                'string'     => 'New password is required.',
                'min_length' => 'New password must be at least 8 characters.',
                'max_length' => 'New password is too long.',
            ] + self::NEW_PASSWORD_ERRORS,
        ],
    ];

    // Rules for a password someone chooses (signup, change password); login accepts any existing password.
    // Same rules as frontend core/auth/password-rules.ts. bcrypt only uses the first 72 bytes.
    private const NEW_PASSWORD_RULES = ['string', 'min_length[8]', 'max_length[72]', 'max_bytes[72]', 'password_chars', 'password_letter', 'password_number', 'password_special'];

    private const NEW_PASSWORD_ERRORS = [
        'max_bytes'          => 'Password is too long (letters like é count as 2 of the 72 characters).',
        'password_chars'     => 'Password must not contain control characters.',
        'password_letter'    => 'Password must include at least one letter (A–Z).',
        'password_number'    => 'Password must include at least one number (0–9).',
        'password_special'   => 'Password must include at least one special character, like @ # $ !',
    ];

    private const EMAIL = [
        'rules'  => ['string', 'required', 'max_length[254]', 'account_email'],
        'errors' => [
            'string'        => 'Email is required.',
            'required'      => 'Email is required.',
            'max_length'    => 'Email is too long.',
            'account_email' => 'Enter a valid email address (English letters, numbers and symbols only).',
        ],
    ];

    private const PROFILE = [
        'name' => [
            'rules'  => ['string', 'required', 'visible', 'max_length[100]', 'single_line'],
            'errors' => [
                'string'      => 'Name is required.',
                'required'    => 'Name is required.',
                'visible'     => 'Name is required.',
                'max_length'  => 'Name is too long.',
                'single_line' => "Name can't contain line breaks or hidden characters.",
            ],
        ],
        'username' => [
            // At least one letter or number: "..." or "___" is not a name.
            'rules'  => ['string', 'regex_match[/^(?=[._]*[a-z0-9])[a-z0-9._]{3,30}$/]'],
            'errors' => [
                'string'      => 'Username is required.',
                'regex_match' => 'Use 3–30 letters, numbers, dots or underscores, with at least one letter or number.',
            ],
        ],
        'email' => self::EMAIL,
        // Spaces and dashes are removed by the controller first.
        'phone' => [
            'rules'  => ['string', 'regex_match[/^\+?\d{10,15}$/]'],
            'errors' => [
                'string'      => 'Phone number is required.',
                'regex_match' => 'Enter a valid phone number (10–15 digits).',
            ],
        ],
    ];

    // --------------------------------------------------------------------
    // Company, clients, items, invoices (backend/src/lib/validation.js and the module schemas)
    // --------------------------------------------------------------------
    // Built in the constructor from the helpers below. The controllers clean values first
    // (trim, '' → null, number coercion, defaults), see BaseController::validated().

    /**
     * The logged-in user's own business ("seller") details.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $seller = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    public array $signature = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    public array $client = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    public array $receipt = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    public array $item = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    public array $invoice = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    public array $invoiceStatus = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    public array $purchase = [];
    public array $vendorPayment = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    public array $cashTransfer = [];

    // Max length of the stored data URL (~180 KB image); the frontend resizes signatures well below this.
    public const MAX_SIGNATURE_LENGTH = 250000;

    public const INVOICE_STATUSES  = ['draft', 'unpaid', 'paid'];
    // How a sale or purchase was paid: later (credit), or on the spot by cash or bank.
    public const PAYMENT_MODES = ['credit', 'cash', 'bank'];
    public const INVOICE_TEMPLATES = ['classic', 'modern', 'minimal'];

    public function __construct()
    {
        parent::__construct();

        // Step 2 adds the 6-digit code that was emailed (see SignupCodes).
        $this->signupDetails = $this->signup;
        $this->signup['code'] = [
            'rules'  => ['string', 'regex_match[/^\d{6}$/]'],
            'errors' => ['string' => 'Enter the 6-digit code we emailed you.', 'regex_match' => 'Enter the 6-digit code we emailed you.'],
        ];
        // Adding an email to an older account: the code emailed to it (AuthService::updateProfile checks it's there).
        $this->profile['emailCode'] = [
            'rules'  => ['permit_empty', 'string', 'regex_match[/^\d{6}$/]'],
            'errors' => ['string' => 'Enter the 6-digit code we emailed you.', 'regex_match' => 'Enter the 6-digit code we emailed you.'],
        ];

        $this->seller = [
            'name'      => self::requiredText('Business name', 150),
            'address'   => self::optionalText('Address', 1000),
            'stateCode' => self::stateCode(true),
            'gstin'     => self::GSTIN,
            'phone'     => self::OPTIONAL_PHONE,
            'email'     => self::OPTIONAL_EMAIL,
            'terms'     => self::optionalText('Terms', 4000),
            // The first account is the primary one, printed on invoices.
            'bankAccounts' => [
                'rules'  => ['list_size[0,' . BankAccountModel::MAX_ACCOUNTS . ']'],
                'errors' => ['list_size' => 'Add up to ' . BankAccountModel::MAX_ACCOUNTS . ' bank accounts.'],
            ],
            // Id of an existing account (kept so receipts stay linked); empty for a new one.
            'bankAccounts.*.id' => [
                'rules'  => ['permit_empty', 'js_number', 'js_integer', 'greater_than[0]'],
                'errors' => ['js_number' => 'Invalid bank account.', 'js_integer' => 'Invalid bank account.', 'greater_than' => 'Invalid bank account.'],
            ],
            'bankAccounts.*.bankName'  => self::optionalText('Bank name', 100),
            'bankAccounts.*.accountNo' => self::optionalText('Account number', 34),
            'bankAccounts.*.ifsc'      => [
                'rules'  => ['permit_empty', 'text', 'regex_match[/^[A-Z]{4}0[A-Z0-9]{6}$/]'],
                'errors' => ['regex_match' => 'Enter a valid 11-character IFSC (e.g. HDFC0001234).'],
            ],
            // Cash book / bank book opening balances (money there before using the app).
            'cashOpeningBalance'             => self::openingAmount('Cash opening balance'),
            'bankAccounts.*.openingBalance'  => self::openingAmount('Opening balance'),
        ];

        $this->signature = [
            'signature' => [
                'rules'  => ['string', 'max_length[' . self::MAX_SIGNATURE_LENGTH . ']', 'image_data_url'],
                'errors' => [
                    'string'         => 'Choose a signature image.',
                    'max_length'     => 'Signature image is too large.',
                    'image_data_url' => 'Upload a PNG, JPG or WebP image.',
                ],
            ],
        ];

        // GSTIN must start with the state code: checked in the Clients controller.
        $this->client = [
            'name'      => self::requiredText('Party name', 150),
            'partyType' => [
                'rules'  => ['in_list[party,expense,income]'],
                'errors' => ['in_list' => 'Choose customer / vendor, expense head or income head.'],
            ],
            'address'   => self::optionalText('Address', 1000),
            // Required for customers / vendors (checked in the Clients controller); heads take the business's state.
            'stateCode' => self::stateCode(true),
            'gstin'     => self::GSTIN,
            'phone'     => self::OPTIONAL_PHONE,
            'email'     => self::OPTIONAL_EMAIL,
            // Owed before using the app: positive = due (Dr), negative = advance (Cr).
            'openingBalance' => [
                'rules'  => ['permit_empty', 'js_number', 'greater_than_equal_to[-9999999999]', 'less_than_equal_to[9999999999]', 'max_decimals[2]'],
                'errors' => [
                    'js_number'             => 'Opening balance must be a number.',
                    'greater_than_equal_to' => 'Opening balance is too large.',
                    'less_than_equal_to'    => 'Opening balance is too large.',
                    'max_decimals'          => 'Opening balance can have at most 2 decimals.',
                ],
            ],
        ];

        $this->receipt = [
            'clientId' => [
                'rules'  => ['js_integer', 'greater_than[0]'],
                'errors' => ['js_integer' => 'Choose a party.', 'greater_than' => 'Choose a party.'],
            ],
            'receiptDate' => [
                'rules'  => ['string', 'iso_date'],
                'errors' => ['string' => 'Receipt date is required.', 'iso_date' => 'Receipt date must be a valid date.'],
            ],
            'mode' => [
                'rules'  => ['in_list[cash,bank]'],
                'errors' => ['in_list' => 'Choose cash or bank.'],
            ],
            // Which of the business's bank accounts a bank receipt went into (checked in the controller).
            'bankAccountId' => [
                'rules'  => ['permit_empty', 'js_number', 'js_integer', 'greater_than[0]'],
                'errors' => ['js_number' => 'Choose one of your bank accounts.', 'js_integer' => 'Choose one of your bank accounts.', 'greater_than' => 'Choose one of your bank accounts.'],
            ],
            'amount' => [
                'rules'  => ['js_number', 'greater_than[0]', 'less_than_equal_to[999999999999.99]', 'max_decimals[2]'],
                'errors' => [
                    'js_number'          => 'Amount must be a number.',
                    'greater_than'       => 'Amount must be more than 0.',
                    'less_than_equal_to' => 'Amount is too large.',
                    'max_decimals'       => 'Amount can have at most 2 decimals.',
                ],
            ],
            'receiptNumber' => self::requiredText('Receipt No.', 40),
            'reference'     => self::optionalText('Narration', 100),
        ];

        $this->item = [
            'name'      => self::requiredText('Product/service name', 200),
            'hsnSac'    => self::HSN_SAC,
            'unit'      => self::UNIT,
            'unitPrice' => self::money('Rate'),
            'gstRate'   => self::GST_RATE,
            // Quantity in hand when starting out, in the item's unit (empty = 0).
            'openingStock' => [
                'rules'  => ['js_number', 'greater_than_equal_to[0]', 'less_than_equal_to[999999999.999]', 'max_decimals[3]'],
                'errors' => [
                    'js_number'             => 'Opening stock must be a number.',
                    'greater_than_equal_to' => "Opening stock can't be negative.",
                    'less_than_equal_to'    => 'Opening stock is too large.',
                    'max_decimals'          => 'Opening stock can have at most 3 decimals.',
                ],
            ],
        ];

        // Due date not before the invoice date: checked in the Invoices controller.
        $this->invoice = [
            'clientId' => [
                'rules'  => ['js_integer', 'greater_than[0]'],
                'errors' => ['js_integer' => 'Choose a party.', 'greater_than' => 'Choose a party.'],
            ],
            'invoiceNumber' => self::requiredText('Invoice number', 40),
            'invoiceDate'   => [
                'rules'  => ['string', 'iso_date'],
                'errors' => ['string' => 'Invoice date is required.', 'iso_date' => 'Invoice date must be a valid date.'],
            ],
            'dueDate' => [
                'rules'  => ['iso_date[nullable]'],
                'errors' => ['iso_date' => 'Due date must be a valid date.'],
            ],
            'placeOfSupplyCode' => self::stateCode(true),
            'transportDetails'  => self::optionalText('Vehicle / transport details', 200),
            'reverseCharge'     => ['rules' => ['boolean']],
            'template' => self::oneOf(self::INVOICE_TEMPLATES),
            'status'   => self::oneOf(self::INVOICE_STATUSES),
            'paymentMode' => [
                'rules'  => ['in_list[' . implode(',', self::PAYMENT_MODES) . ']'],
                'errors' => ['in_list' => 'Choose credit, cash or bank.'],
            ],
            // The business bank account a bank sale was paid into (checked in InvoiceService).
            'paymentBankAccountId' => $this->receipt['bankAccountId'],
            'lines'    => [
                'rules'  => ['list_size[1,200]'],
                'errors' => ['list_size' => 'Add at least one product/service.'],
            ],
            'lines.*.itemId' => [
                'rules'  => ['permit_empty', 'js_number', 'js_integer', 'greater_than[0]'],
                'errors' => [
                    'js_number'    => 'Invalid input: expected number, received NaN',
                    'js_integer'   => 'Invalid input: expected int, received number',
                    'greater_than' => 'Too small: expected number to be >0',
                ],
            ],
            'lines.*.description' => self::requiredText('Product/service', 200),
            'lines.*.narration'   => self::optionalText('Narration', 500),
            'lines.*.hsnSac'      => self::HSN_SAC,
            'lines.*.quantity'    => [
                'rules'  => ['js_number', 'greater_than[0]', 'less_than_equal_to[999999999.999]', 'max_decimals[3]'],
                'errors' => [
                    'js_number'          => 'Quantity must be a number.',
                    'greater_than'       => 'Quantity must be more than 0.',
                    'less_than_equal_to' => 'Quantity is too large.',
                    'max_decimals'       => 'Quantity can have at most 3 decimals.',
                ],
            ],
            'lines.*.unit'      => self::UNIT,
            'lines.*.unitPrice' => self::money('Rate'),
            'lines.*.gstRate'   => self::GST_RATE,
        ];

        // Money paid to a vendor for a purchase; lines use the same rules as invoice lines.
        $this->purchase = [
            'purchaseNumber' => self::requiredText('Purchase No.', 40),
            // The vendor is a saved party (clients row); its name, GSTIN and state are copied onto the bill.
            'clientId' => [
                'rules'  => ['js_integer', 'greater_than[0]'],
                'errors' => ['js_integer' => 'Choose a vendor.', 'greater_than' => 'Choose a vendor.'],
            ],
            'purchaseDate'   => [
                'rules'  => ['string', 'iso_date'],
                'errors' => ['string' => 'Purchase date is required.', 'iso_date' => 'Purchase date must be a valid date.'],
            ],
            'note'  => self::optionalText('Note', 500),
            'paymentMode'          => $this->invoice['paymentMode'],
            'paymentBankAccountId' => $this->receipt['bankAccountId'],
            'lines' => [
                'rules'  => ['list_size[1,200]'],
                'errors' => ['list_size' => 'Add at least one item.'],
            ],
        ] + array_filter($this->invoice, static fn (string $key): bool => str_starts_with($key, 'lines.*.'), ARRAY_FILTER_USE_KEY);

        // Per-line discount, invoices only (purchases are recorded as billed): % of quantity × rate, or rupees off.
        // Over 100% or, in rupees, above the line's amount is refused in the Invoices controller.
        $this->invoice['lines.*.discountType'] = [
            'rules'  => ['in_list[percent,amount]'],
            'errors' => ['in_list' => 'Choose % or ₹ for the discount.'],
        ];
        $this->invoice['lines.*.discountValue'] = [
            'rules'  => ['js_number', 'greater_than_equal_to[0]', 'less_than_equal_to[9999999999]', 'max_decimals[2]'],
            'errors' => [
                'js_number'             => 'Discount must be a number.',
                'greater_than_equal_to' => "Discount can't be negative.",
                'less_than_equal_to'    => 'Discount is too large.',
                'max_decimals'          => 'Discount can have at most 2 decimals.',
            ],
        ];

        // Contra entry: cash deposited into / withdrawn from a bank, or bank to bank (accounts checked in the controller).
        $this->cashTransfer = [
            'transferNumber' => self::requiredText('Voucher No.', 40),
            'transferDate'   => [
                'rules'  => ['string', 'iso_date'],
                'errors' => ['string' => 'Date is required.', 'iso_date' => 'Date must be a valid date.'],
            ],
            'fromMode' => [
                'rules'  => ['in_list[cash,bank]'],
                'errors' => ['in_list' => 'Choose cash or bank.'],
            ],
            'fromBankAccountId' => $this->receipt['bankAccountId'],
            'toMode'            => [
                'rules'  => ['in_list[cash,bank]'],
                'errors' => ['in_list' => 'Choose cash or bank.'],
            ],
            'toBankAccountId' => $this->receipt['bankAccountId'],
            'amount'          => $this->receipt['amount'],
            'reference'       => self::optionalText('Narration', 100),
        ];

        $this->vendorPayment = [
            'paymentNumber' => self::requiredText('Payment No.', 40),
            // The vendor is a saved party (clients row); its name is copied onto the payment.
            'clientId' => [
                'rules'  => ['js_integer', 'greater_than[0]'],
                'errors' => ['js_integer' => 'Choose a vendor.', 'greater_than' => 'Choose a vendor.'],
            ],
            'paymentDate'   => [
                'rules'  => ['string', 'iso_date'],
                'errors' => ['string' => 'Payment date is required.', 'iso_date' => 'Payment date must be a valid date.'],
            ],
            'mode'          => $this->receipt['mode'],
            'bankAccountId' => $this->receipt['bankAccountId'],
            'amount'        => $this->receipt['amount'],
            'reference'     => self::optionalText('Narration', 100),
        ];

        $this->invoiceStatus = [
            'status' => [
                'rules'  => ['in_list[' . implode(',', self::INVOICE_STATUSES) . ']'],
                'errors' => ['in_list' => 'Choose a valid status.'],
            ],
        ];
    }

    // Optional fields are cleaned to null when empty, so permit_empty skips their other rules.

    private const GSTIN = [
        'rules'  => ['gstin'],
        'errors' => ['gstin' => 'Enter a valid 15-character GSTIN.'],
    ];

    private const OPTIONAL_PHONE = [
        'rules'  => ['indian_mobile'],
        'errors' => ['indian_mobile' => 'Enter a valid 10-digit mobile number.'],
    ];

    private const OPTIONAL_EMAIL = [
        'rules'  => ['permit_empty', 'max_length[254]', 'optional_email'],
        'errors' => ['max_length' => 'Email is too long.', 'optional_email' => 'Enter a valid email address.'],
    ];

    // An HSN (goods) or SAC (services) code: 4, 6 or 8 digits. Free text broke the HSN summary on invoices.
    private const HSN_SAC = [
        'rules'  => ['permit_empty', 'text', 'regex_match[/^(\d{4}|\d{6}|\d{8})$/]'],
        'errors' => ['regex_match' => 'HSN/SAC is 4, 6 or 8 digits.'],
    ];

    private const UNIT = [
        'rules'  => ['unit'],
        'errors' => ['unit' => 'Invalid input'],
    ];

    private const GST_RATE = [
        'rules'  => ['js_number', 'greater_than_equal_to[0]', 'less_than_equal_to[100]', 'max_decimals[2]'],
        'errors' => [
            'js_number'             => 'GST % must be a number.',
            'greater_than_equal_to' => "GST % can't be negative.",
            'less_than_equal_to'    => 'GST % must be 100 or less.',
            'max_decimals'          => 'GST % can have at most 2 decimals.',
        ],
    ];

    /**
     * @return array<string, mixed>
     */
    private static function requiredText(string $label, int $max): array
    {
        return [
            'rules'  => ['string', 'required', 'visible', "max_length[{$max}]", 'single_line'],
            'errors' => [
                'string'      => "{$label} is required.",
                'required'    => "{$label} is required.",
                'visible'     => "{$label} is required.",
                'max_length'  => "{$label} is too long.",
                'single_line' => "{$label} can't contain line breaks or hidden characters.",
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * An optional ₹ amount that may be negative (e.g. an overdrawn bank account), like a customer's opening balance.
     *
     * @return array<string, mixed>
     */
    private static function openingAmount(string $label): array
    {
        return [
            'rules'  => ['permit_empty', 'js_number', 'greater_than_equal_to[-9999999999]', 'less_than_equal_to[9999999999]', 'max_decimals[2]'],
            'errors' => [
                'js_number'             => "{$label} must be a number.",
                'greater_than_equal_to' => "{$label} is too large.",
                'less_than_equal_to'    => "{$label} is too large.",
                'max_decimals'          => "{$label} can have at most 2 decimals.",
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function optionalText(string $label, int $max): array
    {
        return [
            'rules'  => ['permit_empty', 'text', "max_length[{$max}]"],
            'errors' => ['max_length' => "{$label} is too long."],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function stateCode(bool $nullable): array
    {
        return [
            'rules'  => [$nullable ? 'state_code[nullable]' : 'state_code'],
            'errors' => ['state_code' => 'Choose a valid state.'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function money(string $label): array
    {
        return [
            'rules'  => ['js_number', 'greater_than_equal_to[0]', 'less_than_equal_to[9999999999]', 'max_decimals[2]'],
            'errors' => [
                'js_number'             => "{$label} must be a number.",
                'greater_than_equal_to' => "{$label} can't be negative.",
                'less_than_equal_to'    => "{$label} is too large.",
                'max_decimals'          => "{$label} can have at most 2 decimals.",
            ],
        ];
    }

    /**
     * @param list<string> $options
     *
     * @return array<string, mixed>
     */
    private static function oneOf(array $options): array
    {
        return [
            'rules'  => ['in_list[' . implode(',', $options) . ']'],
            'errors' => ['in_list' => 'Invalid option: expected one of "' . implode('"|"', $options) . '"'],
        ];
    }
}

<?php

/*
| Banks that take school fees. Each accountant can be given one bank (Staff →
| Edit → "Fees bank"): they then see, verify and flag only the payments made
| through it. The codes are stored on payments.bank and users.fee_bank, and
| the school website sends the same banks ("NBC Bank", "NMB Bank", ...).
*/

return [
    'banks' => [
        'nbc' => 'NBC Bank',
        'nmb' => 'NMB Bank',
        'crdb' => 'CRDB Bank',
    ],
];

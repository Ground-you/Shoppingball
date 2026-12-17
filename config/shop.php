<?php

return [
    // 판매자 정산 화면에서 보여주는 플랫폼 수수료. 판매금액에만 곱한다.
    'fee_rate' => (float) env('SHOP_FEE_RATE', 0.1),
];

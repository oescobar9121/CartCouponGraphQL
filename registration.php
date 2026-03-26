<?php
/**
 * Copyright (c) 2024 - Omnipro (https://www.omni.pro/)
 *
 * @author      Cesar Robledo <cesar.robledo@omni.pro>
 * @date        20/03/23, 6:00 PM
 * @category    Omnipro
 * @module      Omnipro/CartCouponGraphQL
 */

use Magento\Framework\Component\ComponentRegistrar;
ComponentRegistrar::register(
    ComponentRegistrar::MODULE,
    'OEscobar_CartCouponGraphQL',
    __DIR__
);

<?php
/**
 * Copyright (c) 2024 - Osvaldo Escobar Arrieta
 * @author      Osvaldo Escobar <oescobar2101@gmail.com>
 * @date        20/03/2024, 6:00 p.m.
 * @category    OEscobar
 * @module      OEscobar/CartCouponGraphQL
 */

declare(strict_types=1);

namespace OEscobar\CartCouponGraphQL\Model\Resolver;

use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use OEscobar\CustomerGraphQL\Model\GraphQlAuthorization;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\SalesRule\Api\Data\RuleInterface;
use Magento\SalesRule\Api\RuleRepositoryInterface;
use Magento\SalesRule\Api\CouponRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\QuoteGraphQl\Model\Cart\GetCartForUser;
use Magento\Quote\Api\CouponManagementInterface;
use Magento\CustomerGraphQl\Model\Customer\GetCustomer;
use Psr\Log\LoggerInterface;

/**
 * Resolver class CouponResolver
 *
 * @since version 1.0.0
 */
class CouponResolver extends GraphQlAuthorization implements ResolverInterface
{
    private const IS_RSS_INACTIVE = '0';
    private const CART_ID = 'cart_id';
    private const COUPON_TYPE = 'type';
    private const RULE_ID = 'rule_id';

    /**
     * Construct
     *
     * @param RuleRepositoryInterface $ruleRepository
     * @param CouponRepositoryInterface $couponRepository
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param GetCartForUser $getCartForUser
     * @param CouponManagementInterface $couponManagement
     * @param CartRepositoryInterface $quoteRepository
     * @param LoggerInterface $logger
     * @param GetCustomer $getCustomer
     */
    public function __construct(
        protected RuleRepositoryInterface $ruleRepository,
        protected CouponRepositoryInterface $couponRepository,
        protected SearchCriteriaBuilder $searchCriteriaBuilder,
        protected GetCartForUser $getCartForUser,
        protected CouponManagementInterface $couponManagement,
        protected CartRepositoryInterface $quoteRepository,
        private readonly LoggerInterface $logger,
        GetCustomer $getCustomer
    ) {
        parent::__construct($getCustomer);
    }

    /**
     * @inheritdoc
     */
    public function resolve(
        Field $field,
        $context,
        ResolveInfo $info,
        array $value = null,
        array $args = null
    ) {
        $this->validCustomerAuthorization($context);

        if (empty($args[self::CART_ID])) {
            throw new GraphQlInputException(__('Required parameter "cart_id" is missing'));
        }
        $maskedCartId = $args[self::CART_ID];

        try {
            $currentUserId = $context->getUserId();
            $storeId = (int)$context->getExtensionAttributes()->getStore()->getId();
            $cart = $this->getCartForUser->execute($maskedCartId, $currentUserId, $storeId);

            return $this->getCoupons($cart);
        } catch (NoSuchEntityException $e) {
            throw new GraphQlNoSuchEntityException(__($e->getMessage()), $e);
        }
    }

    /**
     * Get Coupons by Products the provided cart
     * Get all rules
     *
     * @param CartInterface $cart
     * @return array
     * @throws GraphQlNoSuchEntityException
     * @throws LocalizedException
     */
    protected function getCoupons(CartInterface $cart): array
    {
        $searchCriteria = $this->searchCriteriaBuilder
            ->addFilter(self::COUPON_TYPE, RuleInterface::COUPON_TYPE_SPECIFIC_COUPON)
            ->create();
        $rules = $this->ruleRepository->getList($searchCriteria)->getItems();

        return $this->getAvailableCoupons($cart, $rules);
    }

    /**
     * Get available coupons for the provided cart
     *
     * @param CartInterface $cart
     * @param mixed $rules
     * @return array
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    protected function getAvailableCoupons(CartInterface $cart, mixed $rules): array
    {
        $availableCoupons = [];
        $cartId = $cart->getId();
        $couponAppliedQuote = $this->couponAppliedQuote($cartId);

        foreach ($rules as $rule) {
            if ($rule->getIsActive()) {

                /* The list of active valid coupons "IS RSS" */
                if($rule->getIsRss() == self::IS_RSS_INACTIVE){
                    continue;
                }

                $coupons = $this->couponRepository->getList(
                    $this->searchCriteriaBuilder->addFilter(self::RULE_ID, $rule->getRuleId())->create()
                )->getItems();

                foreach ($coupons as $coupon) {
                    $couponCode = $coupon->getCode();

                    /* Check specified coupon code applied. */
                    $appliedCouponCode = $this->couponManagement->get($cartId);
                    if ($appliedCouponCode === $couponCode) {
                        continue;
                    }else{
                        /* Check a coupon by code to a specified apply. */
                        $validateCoupon = $this->validateCoupon($cartId, $couponCode);
                        if (!$validateCoupon) {
                            continue;
                        }
                    }

                    $availableCoupons[] = $this->getActiveCoupons($rule, $coupon);
                }
            }
        }

        // If exist is a coupon, reset the coupon in the quote
        if($couponAppliedQuote){
            $this->resetCouponToQuote($cartId, $couponAppliedQuote);
        }

        return $availableCoupons;
    }

    /**
     * Returns information for a coupon applied specified in the cart.
     *
     * @param string|int $cartId The cart ID.
     * @return string|null The coupon code data.
     */
    public function couponAppliedQuote(string|int $cartId): ?string {
        try {
            $quote = $this->quoteRepository->getActive($cartId);

            return $quote->getCouponCode();
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Function to validate and apply a coupon code to the cart
     * If no coupon code is applied, set the provided check coupon code, not save
     *
     * @param string|int $cartId
     * @param string $couponCode
     * @return bool
     */
    public function validateCoupon(string|int $cartId, string $couponCode): bool {
        try {
            $this->couponManagement->set($cartId, $couponCode);
            $this->couponManagement->remove($cartId);

            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Reset coupon in a specified applied in the cart.
     *
     * @param string|int $cartId
     * @param string $couponAppliedQuote
     * @return void
     */
    public function resetCouponToQuote(string|int $cartId, string $couponAppliedQuote): void {
        try {
            $this->couponManagement->set($cartId, $couponAppliedQuote);
        } catch (\Exception $e) {
            $this->logger->error($e->getMessage());
        }
    }

    /**
     * Get information coupon and rule the provided cart
     *
     * @param mixed $rule
     * @param mixed $coupon
     * @return array
     */
    protected function getActiveCoupons(mixed $rule, mixed $coupon): array
    {
        return [
            'rule_id' => $rule->getRuleId(),
            'code' => $coupon->getCode(),
            'name' => $rule->getName(),
            'description'  => $rule->getDescription()
        ];
    }
}

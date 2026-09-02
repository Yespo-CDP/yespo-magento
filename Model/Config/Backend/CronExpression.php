<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Config\Backend;

use Magento\Cron\Model\Schedule;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;

/**
 * Class CronExpression
 * @package Yespo\Cdp\Model\Config\Backend
 */
class CronExpression extends Value
{
    private const FIELD_COUNT = 5;

    /**
     * CronExpression constructor.
     * @param Context $context
     * @param Registry $registry
     * @param ScopeConfigInterface $config
     * @param TypeListInterface $cacheTypeList
     * @param Schedule $schedule
     * @param AbstractResource|null $resource
     * @param AbstractDb|null $resourceCollection
     * @param array $data
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly Schedule $schedule,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    /**
     * @return $this
     * @throws LocalizedException
     */
    public function beforeSave()
    {
        $value = trim((string) $this->getValue());
        if ($value !== '') {
            $this->validateCronExpression($value);
        }
        return parent::beforeSave();
    }

    /**
     * @param string $value
     * @return void
     * @throws LocalizedException
     */
    private function validateCronExpression(string $value): void
    {
        $fields = preg_split('/\s+/', $value);
        if ($fields === false || count($fields) !== self::FIELD_COUNT) {
            throw new LocalizedException(
                __(
                    '%1 must be a standard 5-field cron expression (minute hour day month weekday), got "%2".',
                    (string) $this->getPath(),
                    $value
                )
            );
        }

        foreach ($fields as $field) {
            try {
                $this->schedule->matchCronExpression($field, 0);
            } catch (\Throwable $e) {
                throw new LocalizedException(
                    __(
                        '%1 has an invalid cron field "%2": %3',
                        (string) $this->getPath(),
                        $field,
                        $e->getMessage()
                    )
                );
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace Guzco\Radar\Helper;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;

class Config
{
    private const XML_PATH_ENABLED = 'guzco_radar/general/enabled';
    private const XML_PATH_WEBHOOK_URL = 'guzco_radar/general/webhook_url';
    private const XML_PATH_WEBHOOK_SECRET = 'guzco_radar/general/webhook_secret';

    private ScopeConfigInterface $scopeConfig;
    private EncryptorInterface $encryptor;

    public function __construct(ScopeConfigInterface $scopeConfig, EncryptorInterface $encryptor)
    {
        $this->scopeConfig = $scopeConfig;
        $this->encryptor = $encryptor;
    }

    public function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_ENABLED,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT
        );
    }

    public function getWebhookUrl(): ?string
    {
        $url = $this->scopeConfig->getValue(
            self::XML_PATH_WEBHOOK_URL,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT
        );
        if ($url && !str_starts_with($url, 'https://')) {
            return null;
        }
        return $url;
    }

    public function getWebhookSecret(): ?string
    {
        $value = $this->scopeConfig->getValue(
            self::XML_PATH_WEBHOOK_SECRET,
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT
        );
        if ($value) {
            return $this->encryptor->decrypt($value);
        }
        return null;
    }
}

<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\ServiceWorker;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Filesystem;

/**
 * Writes, reads and deletes the per-website Web Push service worker file.
 */
class Writer
{
    private const SW_FILENAME_PATTERN = 'push-yespo-sw-%d.js';

    private const SW_FILENAME_REGEX = '/^push-yespo-sw-(\d+)\.js$/';

    /**
     * @param Filesystem $filesystem
     */
    public function __construct(private readonly Filesystem $filesystem)
    {
    }

    /**
     * @param int $websiteId
     * @param string $content
     * @return void
     * @throws FileSystemException
     */
    public function write(int $websiteId, string $content): void
    {
        $pubDir = $this->filesystem->getDirectoryWrite(DirectoryList::PUB);
        $pubDir->writeFile($this->fileName($websiteId), $content);
    }

    /**
     * @param int $websiteId
     * @return void
     * @throws FileSystemException
     */
    public function delete(int $websiteId): void
    {
        $pubDir = $this->filesystem->getDirectoryWrite(DirectoryList::PUB);
        $fileName = $this->fileName($websiteId);
        if ($pubDir->isFile($fileName)) {
            $pubDir->delete($fileName);
        }
    }

    /**
     * @param int $websiteId
     * @return bool
     * @throws FileSystemException
     */
    public function exists(int $websiteId): bool
    {
        return $this->filesystem->getDirectoryWrite(DirectoryList::PUB)->isFile($this->fileName($websiteId));
    }

    /**
     * @param int $websiteId
     * @return string
     */
    public function fileName(int $websiteId): string
    {
        return sprintf(self::SW_FILENAME_PATTERN, $websiteId);
    }

    /**
     * @param string $fileName
     * @return int|null
     */
    public function matchWebsiteId(string $fileName): ?int
    {
        if (preg_match(self::SW_FILENAME_REGEX, $fileName, $matches) !== 1) {
            return null;
        }
        return (int) $matches[1];
    }
}

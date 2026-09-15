<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * This module is developed for Magento® by Yespo.
 * Magento® is a trademark of Adobe Inc.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Unit\Model\ServiceWorker;

use Yespo\Cdp\Model\ServiceWorker\Writer;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class WriterTest extends TestCase
{
    private Filesystem&MockObject $filesystem;
    private Writer $writer;

    protected function setUp(): void
    {
        $this->filesystem = $this->createMock(Filesystem::class);
        $this->writer     = new Writer($this->filesystem);
    }

    public function testWriteCallsWriteFileOnPubDirectoryWithWebsiteScopedName(): void
    {
        $pubWrite = $this->createMock(WriteInterface::class);
        $pubWrite->expects($this->once())->method('writeFile')
            ->with('push-yespo-sw-5.js', 'sw content here');

        $this->filesystem->method('getDirectoryWrite')
            ->with(DirectoryList::PUB)
            ->willReturn($pubWrite);

        $this->writer->write(5, 'sw content here');
    }

    public function testDeleteRemovesFileWhenPresent(): void
    {
        $pubWrite = $this->createMock(WriteInterface::class);
        $pubWrite->method('isFile')->with('push-yespo-sw-5.js')->willReturn(true);
        $pubWrite->expects($this->once())->method('delete')->with('push-yespo-sw-5.js');

        $this->filesystem->method('getDirectoryWrite')
            ->with(DirectoryList::PUB)
            ->willReturn($pubWrite);

        $this->writer->delete(5);
    }

    public function testDeleteSkipsWhenFileAbsent(): void
    {
        $pubWrite = $this->createMock(WriteInterface::class);
        $pubWrite->method('isFile')->willReturn(false);
        $pubWrite->expects($this->never())->method('delete');

        $this->filesystem->method('getDirectoryWrite')
            ->with(DirectoryList::PUB)
            ->willReturn($pubWrite);

        $this->writer->delete(5);
    }

    public function testExistsReturnsTrueWhenFilePresent(): void
    {
        $pubWrite = $this->createMock(WriteInterface::class);
        $pubWrite->method('isFile')->with('push-yespo-sw-5.js')->willReturn(true);
        $this->filesystem->method('getDirectoryWrite')->with(DirectoryList::PUB)->willReturn($pubWrite);

        $this->assertTrue($this->writer->exists(5));
    }

    public function testExistsReturnsFalseWhenFileAbsent(): void
    {
        $pubWrite = $this->createMock(WriteInterface::class);
        $pubWrite->method('isFile')->willReturn(false);
        $this->filesystem->method('getDirectoryWrite')->with(DirectoryList::PUB)->willReturn($pubWrite);

        $this->assertFalse($this->writer->exists(5));
    }

    public function testFileNameFormatsWebsiteId(): void
    {
        $this->assertSame('push-yespo-sw-5.js', $this->writer->fileName(5));
    }

    public function testMatchWebsiteIdParsesValidFileName(): void
    {
        $this->assertSame(5, $this->writer->matchWebsiteId('push-yespo-sw-5.js'));
    }

    public function testMatchWebsiteIdReturnsNullForUnrelatedPath(): void
    {
        $this->assertNull($this->writer->matchWebsiteId('manifest.json'));
        $this->assertNull($this->writer->matchWebsiteId('push-yespo-sw.js'));
        $this->assertNull($this->writer->matchWebsiteId('push-yespo-sw-abc.js'));
    }
}

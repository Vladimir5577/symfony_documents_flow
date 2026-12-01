<?php

declare(strict_types=1);

namespace App\Tests\Service\Archive;

use App\Service\Archive\ArchivePresenter;
use PHPUnit\Framework\TestCase;

final class ArchivePresenterTest extends TestCase
{
    public function testSnippetSplitsMatchesAndDecodesEntities(): void
    {
        $segments = (new ArchivePresenter())->snippet('Акт &lt;№5&gt; по <b>договору</b> и <b>договора</b>м');

        self::assertSame([
            ['text' => 'Акт <№5> по ', 'match' => false],
            ['text' => 'договору', 'match' => true],
            ['text' => ' и ', 'match' => false],
            ['text' => 'договора', 'match' => true],
            ['text' => 'м', 'match' => false],
        ], $segments);
    }

    public function testSnippetDropsForeignTags(): void
    {
        $segments = (new ArchivePresenter())->snippet('<script>x</script><b>да</b>');

        self::assertSame([['text' => 'x', 'match' => false], ['text' => 'да', 'match' => true]], $segments);
    }
}

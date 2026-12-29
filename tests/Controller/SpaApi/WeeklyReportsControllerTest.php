<?php

declare(strict_types=1);

namespace App\Tests\Controller\SpaApi;

use App\Repository\Analytics\AnalyticsReportRepository;
use App\Repository\Analytics\AnalyticsReportValueRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

final class WeeklyReportsControllerTest extends KernelTestCase
{
    public static function queries(): iterable
    {
        foreach ([
            'citizen-appeals' => 'citizen_appeal',
            'clients-department' => 'clients_department',
            'finance' => 'finance',
            'hr' => 'hr',
            'mechanics' => 'mechanics',
        ] as $path => $category) {
            yield "$path default" => [$path, $category, [], null, null, 12, 0];
            yield "$path invalid" => [$path, $category, ['from' => 'bad', 'to' => '', 'limit' => '0', 'offset' => '-2'], null, null, 12, 0];
            yield "$path max" => [$path, $category, ['from' => '2026-02-31', 'to' => '2026-05-01', 'limit' => '101'], '2026-02-31', '2026-05-01', 100, 0];
            yield "$path empty" => [$path, $category, ['limit' => '2', 'offset' => '2'], null, null, 2, 2];
        }
    }

    #[DataProvider('queries')]
    public function testWeeklyReports(string $path, string $category, array $query, ?string $from, ?string $to, int $limit, int $offset): void
    {
        $first = ['startDate' => '2026-03-02', 'endDate' => '2026-03-08'];
        $second = ['startDate' => '2026-03-09', 'endDate' => '2026-03-15'];
        $row = static fn (array $week, int $id, ?int $parent, ?string $number, ?string $json) => [
            'start_date' => $week['startDate'], 'end_date' => $week['endDate'],
            'vm_id' => $id, 'parent_vm_id' => $parent, 'business_key' => "k$id",
            'name' => "Metric $id", 'unit' => null, 'value_number' => $number, 'value_json' => $json,
        ];
        $reports = $this->createMock(AnalyticsReportRepository::class);
        $reports->expects(self::once())->method('findAvailableWeeksByCategory')
            ->with($category, $from, $to)->willReturn([$second, $first]);
        $values = $this->createMock(AnalyticsReportValueRepository::class);
        $values->expects(self::once())->method('findReportsWithMetricTree')
            ->with($category, $from, $to, $limit, $offset)->willReturn($offset ? [] : [
                $row($first, 1, null, '0', null),
                $row($first, 3, 1, null, '{bad'),
                $row($first, 2, 1, '1.5', '[]'),
                $row($second, 1, null, null, '{"key":0}'),
            ]);

        $container = self::getContainer();
        $container->set(AnalyticsReportRepository::class, $reports);
        $container->set(AnalyticsReportValueRepository::class, $values);
        $request = Request::create("/spa/api/analytics/$path/reports", 'GET', $query);
        $request->attributes->add($container->get('router')->matchRequest($request));
        self::assertSame('spa_api_analytics_'.str_replace('-', '_', $path).'_reports', $request->attributes->get('_route'));
        $controller = $container->get('controller_resolver')->getController($request);
        $response = $controller(...$container->get('argument_resolver')->getArguments($request, $controller));

        $node = static fn (int $id, int|float|null $number, ?array $json, array $children = []) => [
            'metric_key' => "k$id", 'name' => "Metric $id", 'unit' => null,
            'valueNumber' => $number, 'valueJSON' => $json, 'children' => $children,
        ];
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            'availableWeeks' => [$second, $first],
            'weeks' => $offset ? [] : [
                $first + ['reports' => [$node(1, 0, null, [$node(3, null, null), $node(2, 1.5, null)])]],
                $second + ['reports' => [$node(1, null, ['key' => 0])]],
            ],
        ], json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR));
    }
}

<?php

namespace OpenCart\CLI\Tests\Unit;

use OpenCart\CLI\Application;
use OpenCart\CLI\Commands\Extension\DisableCommand;
use OpenCart\CLI\Commands\Order\UpdateStatusCommand;
use OpenCart\CLI\Commands\Order\ViewCommand;
use OpenCart\CLI\Commands\User\CreateCommand;
use OpenCart\CLI\Commands\User\DeleteCommand;
use OpenCart\CLI\Commands\User\ListCommand;
use OpenCart\CLI\Support\ExtensionHelper;
use OpenCart\CLI\Support\OpenCartRuntime;
use OpenCart\CLI\Support\ProductPayloadBuilder;
use OpenCart\CLI\Tests\Helpers\FakeDb;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class OpenCartFourDifferencesTest extends TestCase
{
    public function testProductPayloadUsesShortGettersAndDecodesVariantData(): void
    {
        $builder = new ProductPayloadBuilder($this->runtime(new class {
            public function getProduct(int $id): array
            {
                return ['product_id' => $id, 'sku' => '', 'variant' => '{"5":"10"}', 'override' => ''];
            }
            public function getDescriptions(int $id): array
            {
                return [1 => ['name' => 'Phone']];
            }
            public function getOptions(int $id): array
            {
                return [
                    ['type' => 'date', 'value' => '2027-01-01', 'product_option_value' => []],
                    ['type' => 'select', 'value' => '', 'product_option_value' => [['quantity' => 1]]],
                ];
            }
            public function getCodes(int $id): array
            {
                return [['code' => 'SKU', 'value' => 'OLD'], ['code' => 'EAN', 'value' => '123']];
            }
        }));

        $payload = $builder->applyUpdates((array) $builder->loadEditablePayload(7), ['sku' => 'NEW']);

        $this->assertSame([5 => '10'], $payload['variant']);
        $this->assertSame([], $payload['override']);
        $this->assertArrayNotHasKey('product_option_value', $payload['product_option'][0]);
        $this->assertCount(1, $payload['product_option'][1]['product_option_value']);
        $this->assertSame('Phone', $payload['product_description'][1]['name']);
        $this->assertSame(['EAN' => '123', 'SKU' => 'NEW'], array_column($payload['product_code'], 'value', 'code'));
        $this->assertArrayNotHasKey('product_recurring', $payload);
    }

    public function testVariantUpdatesAreMarkedAsOverridesAndMastersUpdateTheirVariants(): void
    {
        $model = new class {
            public $calls = [];
            public function editProduct(int $id, array $data): void
            {
                $this->calls[] = ['editProduct', $id];
            }
            public function editVariants(int $id, array $data): void
            {
                $this->calls[] = ['editVariants', $id];
            }
        };
        $builder = new ProductPayloadBuilder($this->runtime($model));
        $variant = ['master_id' => 5, 'override' => ['variant' => ['5' => '1']], 'product_code' => []];
        $updates = ['price' => 20.0, 'status' => 0, 'sku' => 'S', 'quantity' => 3, 'name' => 'N', 'model' => null];

        $payload = $builder->applyUpdates($variant, $updates);

        $this->assertSame([
            'variant' => ['5' => '1'],
            'price' => '1',
            'status' => '1',
            'product_code' => '1',
            'product_description' => [1 => ['name' => '1']],
        ], $payload['override']);
        $this->assertArrayNotHasKey('override', $builder->applyUpdates(['master_id' => 0], $updates));

        $builder->save(7, $payload);
        $this->assertSame([['editProduct', 7], ['editVariants', 7]], $model->calls);
    }

    /**
     * @testWith ["2.3.0.2", "a&amp;b&lt;&#039;&quot;", "date_added"]
     *           ["3.0.5.0", "a&b<'\"", "date_added"]
     *           ["3.0.5.1", "a&amp;b&lt;'&quot;", "date_added"]
     *           ["4.0.2.3", "a&amp;b&lt;'&quot;", "date_added"]
     *           ["4.1.0.4", "a&amp;b&lt;'&quot;", "u.date_added"]
     */
    public function testUserCommandsMatchEachVersion(string $version, string $password, string $sort): void
    {
        $model = new class {
            public $user;
            public $filter;
            public function getUserByUsername(string $name): array
            {
                return [];
            }
            public function getUserByEmail(string $email): array
            {
                return [];
            }
            public function addUser(array $data): int
            {
                $this->user = $data;
                return 2;
            }
            public function getUsers(array $filter): array
            {
                $this->filter = $filter;
                return [];
            }
        };
        $runtime = $this->runtime($model);

        $this->execute(CreateCommand::class, $runtime, $version, [
            'username' => 'mtx', 'email' => 'm@example.test', 'password' => "a&b<'\"",
            '--firstname' => 'A', '--lastname' => 'B',
        ]);
        $this->execute(ListCommand::class, $runtime, $version, ['--sort' => 'date_added']);

        $this->assertSame($password, $model->user['password']);
        $this->assertSame($sort, $model->filter['sort']);
    }

    public function testUserDeletionReportsFailedCleanupExceptForTheKnownMissingTable(): void
    {
        $model = new class {
            public $message = "Error: Table 'x.oc_user_history' doesn't exist";
            public function getUserByUsername(string $name): array
            {
                return ['user_id' => 2, 'username' => $name];
            }
            public function getUser(int $id): array
            {
                return [];
            }
            public function deleteUser(int $id): void
            {
                throw new \Exception($this->message);
            }
        };
        $arguments = ['user' => 'mtx', '--force' => true];

        $this->execute(DeleteCommand::class, $this->runtime($model), '4.0.2.3', $arguments);
        $model->message = 'Lost connection';
        $output = $this->execute(DeleteCommand::class, $this->runtime($model), '4.1.0.4', $arguments, 1);

        $this->assertStringContainsString('The user was deleted, but', $output);
    }

    public function testOrderViewShowsGuestNameAndStructuredPaymentMethod(): void
    {
        $model = new class {
            public function getOrder(int $id): array
            {
                return [
                    'order_id' => $id, 'firstname' => 'Jane', 'lastname' => 'Doe', 'email' => 'j@example.test',
                    'order_status' => 'Pending', 'currency_code' => 'EUR', 'total' => '10',
                    'payment_method' => ['name' => 'Cash', 'code' => 'cod.cod'], 'shipping_method' => [],
                    'date_added' => '2027-01-01', 'date_modified' => '2027-01-01',
                ];
            }
            public function getProducts(int $id): array
            {
                return [];
            }
            public function getTotals(int $id): array
            {
                return [];
            }
            public function getHistories(int $id, int $start, int $limit): array
            {
                return [
                    ['order_status' => 'Shipped', 'notify' => 0, 'comment' => '', 'date_added' => '2027-01-01'],
                ];
            }
        };

        $output = $this->execute(ViewCommand::class, $this->runtime($model), '4.1.0.4', ['order-id' => 1]);

        $this->assertStringContainsString('Jane Doe', $output);
        $this->assertStringContainsString('Cash', $output);
        $this->assertStringContainsString('Shipped', $output);
    }

    public function testOpenCartTwoOrderUpdateNeverEmailsTheCustomer(): void
    {
        $model = new class {
            public $status = 1;
            public $notify;
            public function getOrder(int $id): array
            {
                return ['order_id' => $id, 'order_status_id' => $this->status];
            }
            public function addOrderHistory($id, $statusId, $comment, $notify, $override): void
            {
                $this->notify = $notify;
            }
        };
        $queries = new \ArrayObject();
        $runtime = $this->runtime($model, $queries);
        $arguments = ['order-id' => 1, 'status' => '2', '--notify' => true];

        $this->execute(UpdateStatusCommand::class, $runtime, '2.3.0.2', $arguments);
        $this->assertFalse($model->notify);
        $this->assertStringContainsString(
            "SET notify = '1' WHERE order_history_id = LAST_INSERT_ID()",
            implode("\n", (array) $queries)
        );

        $model->status = 0;
        $output = $this->execute(UpdateStatusCommand::class, $runtime, '2.3.0.2', $arguments, 1);
        $this->assertStringContainsString('never confirmed', $output);
    }

    public function testExtensionIdentifierAcceptsThePackageOnlyWhereItExists(): void
    {
        $four = new FakeDb(function (string $sql): array {
            return strpos($sql, 'SHOW COLUMNS') === 0 ? [['Field' => 'extension']] : [];
        });
        $target = ExtensionHelper::resolveTypeAndCode($four, 'oc_extension', 'opencart:shipping:flat');

        $this->assertSame(['extension' => 'opencart', 'type' => 'shipping', 'code' => 'flat'], $target);
        $this->assertSame(
            ['type' => 'opencart', 'code' => 'shipping:flat'],
            ExtensionHelper::resolveTypeAndCode(new FakeDb(function (): array {
                return [];
            }), 'oc_extension', 'opencart:shipping:flat')
        );
    }

    public function testDisableRefusesAnExtensionSeveralPackagesProvide(): void
    {
        $queries = new \ArrayObject();
        $db = new FakeDb(function (string $sql) use ($queries) {
            $queries->append($sql);
            if (strpos($sql, 'SELECT DISTINCT extension') === 0) {
                $one = [['extension' => 'opencart']];

                return strpos($sql, "extension = 'opencart'") ? $one : array_merge($one, [['extension' => 'other']]);
            }

            return strpos($sql, 'DELETE') === 0 ? 1 : [['extension_id' => 1]];
        });
        $command = $this->getMockBuilder(DisableCommand::class)
            ->onlyMethods(['requireOpenCart', 'getDatabaseConnection', 'getOpenCartConfig', 'tableExists'])
            ->getMock();
        $command->method('requireOpenCart')->willReturn(true);
        $command->method('getDatabaseConnection')->willReturn($db);
        $command->method('getOpenCartConfig')->willReturn(['db_prefix' => 'oc_']);
        $command->method('tableExists')->willReturn(true);
        $command->setApplication(new Application());
        $tester = new CommandTester($command);

        $this->assertSame(1, $tester->execute(['extension' => 'shipping:flat']));
        $this->assertStringContainsString('opencart, other', $tester->getDisplay());
        $this->assertStringNotContainsString('DELETE', implode("\n", (array) $queries));

        $this->assertSame(0, $tester->execute(['extension' => 'opencart:shipping:flat']), $tester->getDisplay());
        $this->assertStringContainsString(
            "DELETE FROM oc_extension WHERE extension = 'opencart'",
            implode("\n", (array) $queries)
        );
    }

    private function runtime(object $model, ?\ArrayObject $queries = null): OpenCartRuntime
    {
        $registry = new class {
            public function get(string $key)
            {
                return new class {
                    public function get(string $key): int
                    {
                        return 1;
                    }
                    public function language(string $route): array
                    {
                        return [];
                    }
                };
            }
        };
        $runtime = $this->getMockBuilder(OpenCartRuntime::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['model', 'database', 'getDatabasePrefix', 'registry'])
            ->getMock();
        $runtime->method('model')->willReturn($model);
        $runtime->method('getDatabasePrefix')->willReturn('oc_');
        $runtime->method('registry')->willReturn($registry);
        $runtime->method('database')->willReturn(new FakeDb(function (string $sql) use ($queries): array {
            if ($queries) {
                $queries->append($sql);
            }

            return strpos($sql, 'order_status`') !== false ? [['order_status_id' => 2]] : [];
        }));

        return $runtime;
    }

    private function execute(
        string $class,
        OpenCartRuntime $runtime,
        string $version,
        array $input,
        int $exit = 0
    ): string {
        $command = $this->getMockBuilder($class)
            ->onlyMethods(['requireSupportedRuntime', 'getOpenCartVersion', 'getOpenCartRuntime'])
            ->getMock();
        $command->method('requireSupportedRuntime')->willReturn(true);
        $command->method('getOpenCartVersion')->willReturn($version);
        $command->method('getOpenCartRuntime')->willReturn($runtime);
        $command->setApplication(new Application());

        $tester = new CommandTester($command);
        $tester->execute($input);
        $this->assertSame($exit, $tester->getStatusCode(), $tester->getDisplay());

        return $tester->getDisplay();
    }
}

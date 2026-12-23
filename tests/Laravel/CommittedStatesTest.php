<?php

declare(strict_types=1);

use Eznix86\PestStates\Explorer;
use Eznix86\PestStates\Result\FailureKind;
use Eznix86\PestStates\Run;
use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Spec\CallSpec;
use Eznix86\PestStates\Spec\Rule;
use Eznix86\PestStates\Spec\RuleKind;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Stores;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Order;
use Eznix86\PestStates\Tests\Fixtures\Laravel\OutOfStock;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Product;
use Eznix86\PestStates\Tests\Fixtures\Laravel\Purchase;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use Eznix86\PestStates\Tests\Fixtures\UnreducedRun;
use Illuminate\Support\Facades\DB;

function shippedUnpaid(): Closure
{
    return fn (Order $order): bool => $order->status === 'shipped' && $order->note !== 'paid';
}

function paidStaysPaidInRace(): Closure
{
    return fn (Order $before, Order $after): bool => $before->note !== 'paid' || $after->note === 'paid';
}

/**
 * @return array{failed: bool, kind: ?FailureKind}
 */
function orderVerdict(string $method, Closure $rule, bool $reduce, RuleKind $kind = RuleKind::Never): array
{
    $call = new CallSpec($method);
    $call->concurrent = 2;
    $call->limit = 1;
    $call->exact = true;

    $spec = new Spec(Order::factory()->pending());
    $spec->testFile = __FILE__;
    $spec->testName = 'race';
    $spec->calls = [$call];
    $spec->mayThrow = [NotAllowed::class];
    $spec->rules = [new Rule($kind, $rule)];

    $result = (new Explorer($spec, Stores::for($spec), Settings::DEFAULT_MAX_STEPS, runs: fn (array $prefix): Run => $reduce ? new Run($prefix) : new UnreducedRun($prefix)))->explore();

    return [
        'failed' => $result->failure !== null,
        'kind' => $result->failure?->kind,
    ];
}

function racingOrders(string $method, bool $real): mixed
{
    $race = expect(Order::factory()->pending())
        ->canReceive($method)->concurrently(2)->once()
        ->mayThrow(NotAllowed::class);

    return $real ? $race->onConnection('testing') : $race;
}

function shipCommitTrace(): string
{
    return <<<'TRACE'
        #1  begin
        #2  begin
        #1  update orders set status = 'shipped' where orders.id = 1
        #1  commit
        TRACE;
}

function racingProducts(string $method, bool $real): mixed
{
    $race = expect(Product::factory()->stocked(1))
        ->canReceive($method)->concurrently(2)->once()
        ->mayThrow(OutOfStock::class)
        ->watching(Purchase::class);

    return $real ? $race->onConnection('testing') : $race;
}

it('fails a rule that a commit broke and a later commit repaired', function (bool $real) {
    $real && onRealDatabase();

    $message = explorationFailure(fn () => racingOrders('shipOrPay', $real)->toNever(shippedUnpaid()));

    expect($message)
        ->toContain('toNever broken, after 1 step')
        ->toContain("status: 'shipped'")
        ->and(queryTrace($message))->toContain('#1  commit')
        ->and(substr_count(queryTrace($message), 'commit'))->toBe(1);
})->with(['simulated' => false, 'real connections' => true]);

it('fails the rule even when the test lists RuntimeException as a refusal', function (bool $real) {
    $real && onRealDatabase();

    $message = explorationFailure(fn () => racingOrders('shipOrPay', $real)->mayThrow(RuntimeException::class)->onEveryStep(fn (Order $before, Order $after): bool => $before->status !== 'shipped'));

    expect($message)->toContain('onEveryStep broken, after 1 step');
})->with(['simulated' => false, 'real connections' => true]);

it('passes when shipping requires payment', function (bool $real) {
    $real && onRealDatabase();

    racingOrders('shipOnlyWhenPaid', $real)->toNever(shippedUnpaid());
})->with(['simulated' => false, 'real connections' => true]);

it('counts an intermediate committed state as reaching the bug', function (bool $real) {
    $real && onRealDatabase();

    racingOrders('shipOrPay', $real)->not->toNever(shippedUnpaid());
})->with(['simulated' => false, 'real connections' => true]);

it('fails a rule that two writes outside a transaction break between them', function (bool $real) {
    $real && onRealDatabase();

    $message = explorationFailure(fn () => racingOrders('shipThenMarkPaid', $real)->toNever(shippedUnpaid()));

    expect($message)
        ->toContain('toNever broken, after 1 step')
        ->and(queryTrace($message))->toContain("update orders set status = 'shipped'")
        ->not->toContain("set note = 'paid'");
})->with(['simulated' => false, 'real connections' => true]);

it('passes when the same two writes share a transaction', function (bool $real) {
    $real && onRealDatabase();

    racingOrders('shipAndMarkPaidTogether', $real)->toNever(shippedUnpaid());
})->with(['simulated' => false, 'real connections' => true]);

it('does not check a write that the transaction rolled back', function (bool $real) {
    $real && onRealDatabase();

    racingOrders('shipThenRollBack', $real)->toNever(shippedUnpaid());
})->with(['simulated' => false, 'real connections' => true]);

it('does not check a write that the transaction overwrote before it committed', function (bool $real) {
    $real && onRealDatabase();

    racingOrders('shipThenUnship', $real)->toNever(shippedUnpaid());
})->with(['simulated' => false, 'real connections' => true]);

it('runs onEveryStep at each commit with the state before and after it', function (bool $real) {
    $real && onRealDatabase();

    $message = explorationFailure(fn () => racingOrders('payThenRefund', $real)->onEveryStep(paidStaysPaidInRace()));

    expect($message)
        ->toContain('onEveryStep broken, after 1 step')
        ->toContain("note: 'paid' -> ''")
        ->toContain('<- this step');
})->with(['simulated' => false, 'real connections' => true]);

it('gives the same verdict with the reduction on and off', function (string $method, bool $fails) {
    $full = orderVerdict($method, shippedUnpaid(), false);
    $reduced = orderVerdict($method, shippedUnpaid(), true);

    expect($full['failed'])->toBe($fails)
        ->and($reduced['failed'])->toBe($fails)
        ->and($reduced['kind'])->toBe($full['kind']);
})->with([
    'ship then pay' => ['shipOrPay', true],
    'ship only when paid' => ['shipOnlyWhenPaid', false],
    'two writes outside a transaction' => ['shipThenMarkPaid', true],
    'two writes in one transaction' => ['shipAndMarkPaidTogether', false],
    'rolled back' => ['shipThenRollBack', false],
    'overwritten' => ['shipThenUnship', false],
]);

it('gives the same onEveryStep verdict with the reduction on and off', function () {
    $full = orderVerdict('payThenRefund', paidStaysPaidInRace(), false, RuleKind::EveryStep);
    $reduced = orderVerdict('payThenRefund', paidStaysPaidInRace(), true, RuleKind::EveryStep);

    expect($full['kind'])->toBe(FailureKind::StepBroken)->and($reduced['kind'])->toBe($full['kind']);
});

/**
 * @return array{kind: ?FailureKind, paths: int}
 */
function bumpVerdict(Rule $rule, bool $reduce): array
{
    $call = new CallSpec('bump');
    $call->concurrent = 2;
    $call->limit = 1;
    $call->exact = true;

    $spec = new Spec(Product::factory()->stocked(1));
    $spec->testFile = __FILE__;
    $spec->testName = 'race';
    $spec->calls = [$call];
    $spec->rules = [$rule];

    $result = (new Explorer($spec, Stores::for($spec), Settings::DEFAULT_MAX_STEPS, runs: fn (array $prefix): Run => $reduce ? new Run($prefix) : new UnreducedRun($prefix)))->explore();

    return ['kind' => $result->failure?->kind, 'paths' => $result->paths];
}

function firstRowStock(): int
{
    return (int) DB::table('products')->where('id', 1)->value('stock');
}

it('finds a state only an intermediate commit reaches on different rows, with the reduction on', function (RuleKind $kind, Closure $check) {
    DB::table('products')->insert(['stock' => 1]);
    $rule = new Rule($kind, $check);

    $full = bumpVerdict($rule, false);
    $reduced = bumpVerdict($rule, true);

    expect($full['kind'])->not->toBeNull()
        ->and($reduced['kind'])->toBe($full['kind']);
})->with([
    'a state' => [RuleKind::Never, fn (Product $product): bool => $product->stock === 2 && firstRowStock() === 1],
    'a step' => [RuleKind::EveryStep, fn (Product $before, Product $after): bool => ! ($before->stock === 2 && firstRowStock() === 2)],
]);

it('checks the commit before an afterCommit callback that queries lets the other request commit', function (bool $real) {
    $real && onRealDatabase();

    $message = explorationFailure(fn () => racingOrders('shipWithQueryingCallback', $real)->toNever(shippedUnpaid()));

    expect($message)->toContain('toNever broken, after 1 step')
        ->and(queryTrace($message))->toBe(shipCommitTrace());
})->with(['simulated' => false, 'real connections' => true]);

it('checks the commit before an afterCommit callback that throws', function (bool $real) {
    $real && onRealDatabase();

    $message = explorationFailure(fn () => racingOrders('shipWithThrowingCallback', $real)->toNever(shippedUnpaid()));

    expect($message)->toContain('toNever broken, after 1 step')
        ->and(queryTrace($message))->toBe(shipCommitTrace());
})->with(['simulated' => false, 'real connections' => true]);

it('checks the commit of a transaction that lost a nested level to a swallowed deadlock', function (bool $real) {
    $real && onRealDatabase();

    $message = explorationFailure(fn () => racingOrders('shipAfterSwallowedDeadlock', $real)->toNever(shippedUnpaid()));

    expect($message)->toContain('toNever broken, after 1 step')
        ->and(queryTrace($message))->toBe(shipCommitTrace());
})->with(['simulated' => false, 'real connections' => true]);

it('checks a write whose SQL does not start with insert, update or delete', function (bool $real) {
    $real && onRealDatabase();

    $message = explorationFailure(fn () => racingOrders('shipWithCommentedUpdate', $real)->toNever(shippedUnpaid()));

    expect($message)->toContain('toNever broken, after 1 step');
})->with(['simulated' => false, 'real connections' => true]);

it('checks the writes a DDL statement commits inside a transaction', function () {
    onRealDatabase();
    in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) || test()->markTestSkipped('Only MySQL and MariaDB commit on DDL.');

    $message = explorationFailure(fn () => racingOrders('shipThroughImplicitCommit', true)->mayThrow(PDOException::class)->toNever(shippedUnpaid()));

    expect($message)->toContain('toNever broken, after 1 step');
});

it('does not show the commit check a write another request has not committed', function (bool $real) {
    $real && onRealDatabase();
    racingProducts('holdThenRollBack', $real)->toNever(fn (Product $product): bool => $product->stock === 99);
})->with(['simulated' => false, 'real connections' => true]);

it('reports the shortest broken trace of the step, not the first one found', function () {
    $message = explorationFailure(fn () => expect(Product::factory()->stocked(0))
        ->canReceive('logOrder')->concurrently(2)->once()
        ->toNever(fn (Product $product): bool => in_array($product->stock, [10, 23], true)));

    expect(substr_count(queryTrace($message), "\n") + 1)->toBe(3);
});

<?php declare(strict_types=1);
namespace Nevay\OTelSDK\Metrics\Internal\Stream;

use Closure;
use Nevay\OTelSDK\Common\Attributes;
use Nevay\OTelSDK\Metrics\Aggregator;
use Nevay\OTelSDK\Metrics\Data\Data;
use Nevay\OTelSDK\Metrics\Data\DataPoint;
use Nevay\OTelSDK\Metrics\ExemplarReservoir;
use Nevay\OTelSDK\Metrics\Internal\AttributeProcessor\AttributeProcessor;
use Nevay\OTelSDK\Metrics\Internal\Exemplar\ExemplarFilter;
use OpenTelemetry\Context\ContextInterface;
use function hash;
use function ksort;
use function serialize;
use const SORT_STRING;

/**
 * @template TSummary
 * @implements MetricAggregator<TSummary>
 *
 * @internal
 */
final class DefaultMetricAggregator implements MetricAggregator {

    private readonly Aggregator $aggregator;
    private readonly ?AttributeProcessor $attributeProcessor;
    private readonly ExemplarFilter $exemplarFilter;
    private readonly Closure $exemplarReservoir;
    private readonly ?int $cardinalityLimit;
    private readonly string $hash;

    /** @var array<MetricPoint> */
    private array $metricPoints = [];
    /** @var array<ExemplarReservoir> */
    private array $exemplarReservoirs = [];

    /**
     * @param Aggregator<TSummary, Data, DataPoint> $aggregator
     * @param Closure(Aggregator): ExemplarReservoir $exemplarReservoir
     */
    public function __construct(
        Aggregator $aggregator,
        AttributeProcessor $attributeProcessor,
        ExemplarFilter $exemplarFilter,
        Closure $exemplarReservoir,
        ?int $cardinalityLimit,
    ) {
        $this->aggregator = $aggregator;
        $this->attributeProcessor = $attributeProcessor;
        $this->exemplarFilter = $exemplarFilter;
        $this->exemplarReservoir = $exemplarReservoir;
        $this->cardinalityLimit = $cardinalityLimit;
    }

    public function record(float|int $value, Attributes $attributes, ContextInterface $context, int $timestamp): void {
        $processedAttributes = $this->attributeProcessor->process($attributes, $context);
        $index = 0;
        if ($raw = $processedAttributes->toArray()) {
            ksort($raw, SORT_STRING);
            $index = hash('xxh128', serialize($raw), true);
        }

        $metricPoint = $this->metricPoints[$index] ?? null;

        if (!$metricPoint && Overflow::check($this->metricPoints, $index, $this->cardinalityLimit)) {
            $index = Overflow::INDEX;
            $processedAttributes = Overflow::attributes();
            $metricPoint = $this->metricPoints[$index] ?? null;
        }

        $summary = $metricPoint?->summary ?? $this->aggregator->initialize();

        if (!$this->aggregator->record($summary, $value, $attributes, $context, $timestamp)) {
            return;
        }

        if (!$metricPoint) {
            $this->metricPoints[$index] = new MetricPoint(
                $processedAttributes,
                $summary,
            );
        }

        if ($this->exemplarFilter->accepts($value, $attributes, $context, $timestamp)) {
            $this->exemplarReservoirs[$index] ??= ($this->exemplarReservoir)($this->aggregator);
            $this->exemplarReservoirs[$index]->offer($value, $attributes, $context, $timestamp);
        }
    }

    public function collect(int $timestamp): Metric {
        foreach ($this->exemplarReservoirs as $index => $exemplarReservoir) {
            $this->metricPoints[$index]->exemplars = $exemplarReservoir->collect($this->metricPoints[$index]->attributes);
        }
        $metric = new Metric($this->metricPoints, $timestamp);
        $this->metricPoints = [];
        $this->exemplarReservoirs = [];

        return $metric;
    }

    public function equals(MetricAggregator $other): bool {
        if (!$other instanceof self) {
            return false;
        }

        $this->hash ??= self::computeHash($this);
        $other->hash ??= self::computeHash($other);

        return $this->hash === $other->hash;
    }

    private static function computeHash(self $aggregator): string {
        return hash('xxh128', \Opis\Closure\serialize([
            $aggregator->aggregator,
            $aggregator->attributeProcessor,
            $aggregator->exemplarFilter,
            ($aggregator->exemplarReservoir)($aggregator->aggregator),
            $aggregator->cardinalityLimit,
        ]));
    }
}

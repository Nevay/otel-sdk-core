<?php declare(strict_types=1);
namespace Nevay\OTelSDK\Metrics\Internal\Exemplar;

use Closure;
use Nevay\OTelSDK\Metrics\Aggregator;
use Nevay\OTelSDK\Metrics\Exemplar\AlignedHistogramBucketExemplarReservoir;
use Nevay\OTelSDK\Metrics\Exemplar\SimpleFixedSizeExemplarReservoir;
use Nevay\OTelSDK\Metrics\Internal\Aggregation\Base2ExponentialBucketHistogramAggregator;
use Nevay\OTelSDK\Metrics\Internal\Aggregation\ExplicitBucketHistogramAggregator;
use Random\Engine\PcgOneseq128XslRr64;
use Random\Randomizer;
use function min;

/**
 * @internal
 */
final class ExemplarReservoirs {

    /**
     * @see https://opentelemetry.io/docs/specs/otel/metrics/sdk/#exemplar-defaults
     */
    public static function defaultFactory(): Closure {
        static $randomizer = new Randomizer(new PcgOneseq128XslRr64());

        return static fn(Aggregator $aggregator) => match (true) {
            $aggregator instanceof ExplicitBucketHistogramAggregator && $aggregator->boundaries
                => new AlignedHistogramBucketExemplarReservoir($aggregator->boundaries, $randomizer),
            $aggregator instanceof Base2ExponentialBucketHistogramAggregator
                => new SimpleFixedSizeExemplarReservoir(min(20, $aggregator->maxSize), $randomizer),
            default => new SimpleFixedSizeExemplarReservoir(1, $randomizer),
        };
    }
}

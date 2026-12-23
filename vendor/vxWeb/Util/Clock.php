<?php

    namespace vxWeb\Util;

    use Psr\Clock\ClockInterface;
    class Clock implements ClockInterface
    {
        /**
         * @inheritDoc
         */
        public function now(): \DateTimeImmutable
        {
            return new \DateTimeImmutable('now');
        }
    }
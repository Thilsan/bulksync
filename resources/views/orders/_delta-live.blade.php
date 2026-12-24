{{--
    The same chip as _delta, for a figure whose period before arrives after
    the page has drawn (see dashPrev). Shows nothing until it arrives, and
    nothing if that period cannot be compared fairly.

    @param string $cur   the figure now, as a JS number literal
    @param string $prev  a JS expression for the figure before, evaluated
                         against `p` (the answer), e.g. "p.totals?.revenue"
    @param string $good  'up', 'down' or '' (neither)
    @param bool   $bare  text only, no pill
--}}
@php $call = "dashChange({$cur}, {$prev}, '" . ($good ?? '') . "')"; @endphp
<template x-if="p && {{ $call }}">
    <span class="{{ ($bare ?? false) ? '' : 'dash-pill rounded-full px-2 py-0.5' }} text-xs font-semibold tabular-nums whitespace-nowrap"
          :class="{{ $call }}.cls" x-text="{{ $call }}.text" :title="'Compared with ' + p.range" data-delta-live></span>
</template>

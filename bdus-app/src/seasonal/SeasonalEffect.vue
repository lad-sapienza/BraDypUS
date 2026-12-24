<!--
  Seasonal decoration of the login page. To remove it: delete this folder and the
  two lines that mention SeasonalEffect in views/LoginView.vue. Out of season it
  renders nothing. A new season is one more entry in seasons.js plus its styles.
-->
<template>
  <div v-if="season" class="seasonal" :class="`seasonal--${season}`" aria-hidden="true">
    <span v-for="(style, i) in particles" :key="i" :style="style" />
  </div>
</template>

<script setup>
import { seasonOn } from './seasons'

const season = seasonOn(new Date())

const random = (min, max) => min + Math.random() * (max - min)

const particles = Array.from({ length: 60 }, () => {
  const duration = random(9, 20)
  const size = random(3, 8)
  return {
    left: `${random(0, 100)}%`,
    width: `${size}px`,
    height: `${size}px`,
    opacity: random(0.35, 0.9),
    animationDuration: `${duration}s`,
    // negative: the page opens with the snow already falling
    animationDelay: `-${random(0, duration)}s`,
    '--drift': `${random(-60, 60)}px`,
  }
})
</script>

<style scoped>
.seasonal {
  position: fixed;
  inset: 0;
  overflow: hidden;
  pointer-events: none;
  z-index: 10;
}

/* ── Snow ──────────────────────────────────────────────────────────────── */
.seasonal--snow span {
  position: absolute;
  top: -10px;
  border-radius: 50%;
  background: #a9c6e8; /* visible on the light background */
  animation: snow-fall linear infinite;
}
:global(.dark-mode .seasonal--snow span) {
  background: #fff;
}
@keyframes snow-fall {
  to { transform: translate(var(--drift), calc(100vh + 20px)); }
}

@media (prefers-reduced-motion: reduce) {
  .seasonal { display: none; }
}
</style>

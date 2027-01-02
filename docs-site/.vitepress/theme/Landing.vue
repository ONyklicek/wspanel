<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue'
import { useData, withBase } from 'vitepress'
import { cs, en } from './landing-texts'

const { lang } = useData()
const english = computed(() => lang.value.startsWith('en'))
const t = computed(() => (english.value ? en : cs))
const to = (path: string) => withBase((english.value ? '/en' : '') + path)
const shot = (name: string, theme: 'light' | 'dark') =>
  withBase(`/screens/${name}-${english.value ? 'en' : 'cs'}-${theme}.webp`)

const command = 'curl -fsSL https://github.com/ONyklicek/wspanel/releases/latest/download/get.sh | sudo bash'
const copied = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined
async function copy() {
  try {
    await navigator.clipboard.writeText(command)
  } catch {
    return // no clipboard (plain HTTP): the command can still be selected
  }
  copied.value = true
  clearTimeout(timer)
  timer = setTimeout(() => (copied.value = false), 2000)
}
onBeforeUnmount(() => clearTimeout(timer))

const firstRuns = ref(true)
</script>

<template>
  <div class="landing">
    <header class="hero">
      <div class="wrap">
        <h1>{{ t.hero.title }}</h1>
        <p class="lead">{{ t.hero.lead }}</p>
        <div class="unit command">
          <span class="led on" aria-hidden="true" />
          <code tabindex="0">{{ command }}</code>
          <button type="button" @click="copy"><span aria-live="polite">{{ copied ? t.copied : t.copy }}</span></button>
        </div>
        <p class="actions">
          <a class="button" :href="to('/guide/quick-start')">{{ t.hero.start }}</a>
          <a class="button quiet" href="https://github.com/ONyklicek/wspanel">{{ t.hero.source }}</a>
        </p>
        <figure class="shot">
          <img class="on-light" :src="shot('sites', 'light')" :alt="t.hero.alt" width="2040" height="1275" />
          <img class="on-dark" :src="shot('sites', 'dark')" :alt="t.hero.alt" width="2040" height="1275" loading="lazy" />
        </figure>
      </div>
    </header>

    <section class="wrap split">
      <div>
        <h2>{{ t.deploy.title }}</h2>
        <p v-for="p in t.deploy.text" :key="p">{{ p }}</p>
        <p><a :href="to('/deploy/overview')">{{ t.deploy.link }}</a></p>
      </div>
      <figure class="shot">
        <img class="on-light" :src="shot('deploy', 'light')" :alt="t.deploy.alt" width="1600" height="1139" loading="lazy" />
        <img class="on-dark" :src="shot('deploy', 'dark')" :alt="t.deploy.alt" width="1600" height="1139" loading="lazy" />
      </figure>
    </section>

    <section class="mirror">
      <div class="wrap">
        <div class="mirror-text">
          <h2>{{ t.mirror.title }}</h2>
          <p>{{ t.mirror.text }}</p>
          <p><a :href="to('/high-availability/mirror')">{{ t.mirror.link }}</a></p>
        </div>
        <div class="rack">
          <div class="unit server" :class="{ off: !firstRuns }">
            <span class="led" :class="{ on: firstRuns }" aria-hidden="true" />
            <strong>{{ t.mirror.first }}</strong>
            <span>{{ firstRuns ? t.mirror.serves : t.mirror.down }}</span>
          </div>
          <div class="unit server" :class="{ standby: firstRuns }">
            <span class="led" :class="{ on: !firstRuns }" aria-hidden="true" />
            <strong>{{ t.mirror.second }}</strong>
            <span>{{ firstRuns ? t.mirror.copies : t.mirror.took }}</span>
          </div>
          <button type="button" class="button" @click="firstRuns = !firstRuns">
            {{ firstRuns ? t.mirror.cut : t.mirror.restore }}
          </button>
          <p class="state" aria-live="polite">{{ firstRuns ? t.mirror.stateFirst : t.mirror.stateSecond }}</p>
        </div>
      </div>
    </section>

    <section class="wrap">
      <h2>{{ t.parts.title }}</h2>
      <dl class="parts">
        <div v-for="p in t.parts.items" :key="p.name">
          <dt><a :href="to(p.to)">{{ p.name }}</a></dt>
          <dd>{{ p.text }}</dd>
        </div>
      </dl>
    </section>

    <section class="wrap native">
      <div>
        <h2>{{ t.native.title }}</h2>
        <p>{{ t.native.text }}</p>
      </div>
      <dl>
        <div v-for="i in t.native.items" :key="i.name">
          <dt>{{ i.name }}</dt>
          <dd>{{ i.text }}</dd>
        </div>
      </dl>
    </section>

    <section class="wrap split flip">
      <figure class="shot">
        <img class="on-light" :src="shot('load', 'light')" :alt="t.watch.alt" width="1600" height="1139" loading="lazy" />
        <img class="on-dark" :src="shot('load', 'dark')" :alt="t.watch.alt" width="1600" height="1139" loading="lazy" />
      </figure>
      <div>
        <h2>{{ t.watch.title }}</h2>
        <p v-for="p in t.watch.text" :key="p">{{ p }}</p>
        <p><a :href="to('/server/monitoring')">{{ t.watch.link }}</a></p>
      </div>
    </section>

    <section class="wrap fit">
      <div>
        <h2>{{ t.fit.yes }}</h2>
        <ul><li v-for="i in t.fit.yesItems" :key="i">{{ i }}</li></ul>
      </div>
      <div>
        <h2>{{ t.fit.no }}</h2>
        <ul><li v-for="i in t.fit.noItems" :key="i">{{ i }}</li></ul>
      </div>
    </section>

    <section class="wrap end">
      <h2>{{ t.end.title }}</h2>
      <p>{{ t.end.text }}</p>
      <p class="actions">
        <a class="button" :href="to('/guide/quick-start')">{{ t.hero.start }}</a>
        <a class="button quiet" :href="to('/installation/requirements')">{{ t.end.needs }}</a>
      </p>
    </section>
  </div>
</template>

<style scoped>
.landing {
  --paper: #f4f8f9;
  --card: #ffffff;
  --ink: #0f172a;
  --soft: #475569;
  --line: rgba(15, 23, 42, 0.1);
  --teal: #0e7490;
  --deep: #0e7490;
  --link: #0b6580;
  --led: #8ff0b5;
  --ease: cubic-bezier(0.22, 1, 0.36, 1);
  color: var(--ink);
  background: var(--paper);
  font-size: 16px;
  line-height: 1.6;
}
.dark .landing {
  --paper: #0b1417;
  --card: #132025;
  --ink: #e9f1f3;
  --soft: #a4b6bc;
  --line: rgba(233, 241, 243, 0.1);
  --deep: #0b4555;
  --link: #67d3ea;
}
.wrap {
  max-width: 1200px;
  margin: 0 auto;
  padding: 0 32px;
}
section.wrap {
  padding-top: 96px;
}
h1,
h2 {
  font-weight: 600;
  text-wrap: balance;
}
h1 {
  max-width: 14ch;
  font-size: clamp(40px, 6.4vw, 72px);
  line-height: 1.04;
  letter-spacing: -0.03em;
}
h2 {
  margin-bottom: 16px;
  font-size: clamp(28px, 3.2vw, 36px);
  line-height: 1.15;
  letter-spacing: -0.01em;
}
p {
  max-width: 62ch;
  color: var(--soft);
}
p + p {
  margin-top: 12px;
}
p a {
  color: var(--link);
  font-weight: 500;
  text-decoration: underline;
  text-underline-offset: 4px;
}
a:focus-visible,
button:focus-visible,
code:focus-visible {
  outline: 2px solid currentColor;
  outline-offset: 3px;
}

/* The logo's rack unit: what runs has its light on. */
.unit {
  display: flex;
  align-items: center;
  gap: 16px;
  min-height: 64px;
  padding: 0 20px;
  border-radius: 16px;
  background: #ffffff;
  color: #0f172a;
}
.led {
  flex: none;
  width: 14px;
  height: 14px;
  border-radius: 50%;
  background: #94a3b8;
  transition: background-color 180ms var(--ease);
}
.led.on {
  background: #0e7490;
}

.hero {
  overflow: hidden;
  background: linear-gradient(var(--deep) calc(100% - 200px), var(--paper) calc(100% - 200px));
}
.hero .wrap {
  padding-top: 96px;
}
.hero h1 {
  color: #ffffff;
}
.hero .lead {
  max-width: 36rem;
  margin: 24px 0 32px;
  color: #e6f4f7;
  font-size: 19px;
  line-height: 1.55;
}
.command {
  max-width: 1040px;
  padding-right: 12px;
}
.command code {
  flex: 1;
  overflow-x: auto;
  padding: 12px 0;
  background: none;
  color: inherit;
  font-family: var(--vp-font-family-mono);
  font-size: 14px;
  white-space: nowrap;
}
.command button {
  flex: none;
  min-width: 104px;
  height: 40px;
  padding: 0 16px;
  border-radius: 8px;
  background: #e2eef1;
  color: #0b5568;
  font-weight: 600;
  font-size: 14px;
  transition: background-color 150ms var(--ease);
}
.command button:hover {
  background: #cfe3e8;
}
.actions {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  margin-top: 24px;
}
.button,
p .button {
  display: inline-flex;
  align-items: center;
  height: 48px;
  padding: 0 20px;
  border-radius: 10px;
  background: #0f172a;
  color: #ffffff;
  font-weight: 600;
  font-size: 15px;
  text-decoration: none;
  transition: background-color 150ms var(--ease);
}
.button:hover {
  background: #1e293b;
}
.dark .end .button:not(.quiet),
.dark .mirror .button {
  background: #e9f1f3;
  color: #0b1417;
}
.dark .end .button:not(.quiet):hover,
.dark .mirror .button:hover {
  background: #ffffff;
}
.button.quiet {
  background: transparent;
  box-shadow: inset 0 0 0 1px var(--line);
  color: var(--ink);
}
.button.quiet:hover {
  background: var(--line);
}
.hero .button.quiet {
  box-shadow: inset 0 0 0 1px rgba(255, 255, 255, 0.4);
  color: #ffffff;
}
.hero .button.quiet:hover {
  background: rgba(255, 255, 255, 0.1);
}

.shot {
  overflow: hidden;
  margin: 0;
  border: 1px solid var(--line);
  border-radius: 16px;
  background: var(--card);
}
.shot img {
  display: block;
  width: 100%;
  height: auto;
}
.hero .shot {
  margin-top: 64px;
  box-shadow: 0 16px 40px rgba(8, 51, 68, 0.18);
}
.on-dark,
.dark .on-light {
  display: none !important;
}
.dark .on-dark {
  display: block !important;
}

.split {
  display: grid;
  grid-template-columns: minmax(0, 5fr) minmax(0, 8fr);
  gap: 64px;
  align-items: center;
}
.split.flip {
  grid-template-columns: minmax(0, 8fr) minmax(0, 5fr);
}

.mirror {
  margin-top: 96px;
  padding: 96px 0;
  background: color-mix(in srgb, var(--teal) 12%, var(--paper));
}
.mirror .wrap {
  display: grid;
  grid-template-columns: minmax(0, 5fr) minmax(0, 7fr);
  gap: 64px;
  align-items: center;
}
.rack {
  display: grid;
  gap: 12px;
}
.server {
  min-height: 88px;
  background: var(--teal);
  color: #ffffff;
  transition:
    background-color 300ms var(--ease),
    color 300ms var(--ease);
}
.server strong {
  flex: 1;
  font-weight: 600;
  font-size: 18px;
}
.server .led {
  background: rgba(255, 255, 255, 0.35);
}
.server .led.on {
  background: var(--led);
}
.server.standby {
  background: color-mix(in srgb, var(--teal) 30%, var(--card));
  color: var(--ink);
}
.server.off {
  background: var(--card);
  color: var(--soft);
}
.server.standby .led,
.server.off .led {
  background: #8aa0a8;
}
.rack .button {
  justify-self: start;
  margin-top: 12px;
}
.state {
  min-height: 3.2em;
}

.parts {
  margin-top: 32px;
  border-top: 1px solid var(--line);
}
.parts div {
  display: grid;
  grid-template-columns: minmax(0, 4fr) minmax(0, 9fr);
  gap: 32px;
  padding: 20px 0;
  border-bottom: 1px solid var(--line);
}
.parts dt {
  font-weight: 600;
  font-size: 18px;
}
.parts dt a {
  text-decoration: underline;
  text-decoration-color: var(--line);
  text-underline-offset: 5px;
  transition: text-decoration-color 150ms var(--ease);
}
.parts dt a:hover {
  text-decoration-color: currentColor;
}
.parts dd {
  max-width: 68ch;
  margin: 0;
  color: var(--soft);
}

.native {
  display: grid;
  grid-template-columns: minmax(0, 5fr) minmax(0, 8fr);
  gap: 64px;
}
.native dl {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 32px 48px;
  margin: 0;
}
.native dt {
  font-weight: 600;
  font-size: 18px;
}
.native dd {
  margin: 4px 0 0;
  color: var(--soft);
}

.fit {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 64px;
}
.fit ul {
  padding: 0;
  list-style: none;
}
.fit li {
  padding: 12px 0;
  border-top: 1px solid var(--line);
  color: var(--soft);
}
section.end {
  padding-bottom: 96px;
}

@media (max-width: 860px) {
  .wrap {
    padding: 0 20px;
  }
  section.wrap {
    padding-top: 64px;
  }
  .hero .wrap {
    padding-top: 48px;
  }
  .hero .shot {
    margin-top: 40px;
  }
  .hero {
    background: linear-gradient(var(--deep) calc(100% - 96px), var(--paper) calc(100% - 96px));
  }
  .split,
  .split.flip,
  .mirror .wrap,
  .native,
  .fit {
    grid-template-columns: minmax(0, 1fr);
    gap: 32px;
  }
  .split.flip .shot {
    order: 1;
  }
  .mirror {
    margin-top: 64px;
    padding: 64px 0;
  }
  .parts div {
    grid-template-columns: minmax(0, 1fr);
    gap: 4px;
  }
  .native dl {
    grid-template-columns: minmax(0, 1fr);
    gap: 24px;
  }
  .server {
    flex-wrap: wrap;
    gap: 4px 12px;
    align-content: center;
  }
  .server span:last-child {
    flex-basis: 100%;
    padding-left: 26px;
  }
}
@media (prefers-reduced-motion: reduce) {
  .landing * {
    transition: none !important;
  }
}
</style>

<script setup>
import { ref, onMounted, onUnmounted, watch, nextTick, computed } from 'vue';
import WaveSurfer from 'wavesurfer.js';
import SpectrogramPlugin from 'wavesurfer.js/dist/plugins/spectrogram.esm.js';
import { useMediaStore, useEafStore } from '../stores';
import { Visualization } from '../../../shared/visualization.mjs';

const props = defineProps({
  audioUrl: { type: String, required: true },
  visualizationUrl: { type: String, default: null },
  peaksUrl: { type: String, default: null },
  isFullScreen: { type: Boolean, default: false },
});
const mediaStore = useMediaStore();
const eafStore = useEafStore();
const waveformRef = ref(null);
const isLoading = ref(true);
const isReady = ref(false);
const error = ref('');
const loadingMessage = ref('Loading waveform…');
const timelineWidth = computed(() => (mediaStore.duration / 1000) * eafStore.pixelsPerSecond);
const visualization = new Visualization(WaveSurfer, SpectrogramPlugin);
let mounted = false;

const initialize = async () => {
  if (!mounted) return;
  await nextTick();
  if (!mounted || !waveformRef.value) return;
  error.value = ''; isLoading.value = true; isReady.value = false;
  await visualization.load({
    container: waveformRef.value, url: props.audioUrl,
    statusUrl: props.visualizationUrl, peaksUrl: props.peaksUrl,
    duration: mediaStore.toMediaTime(mediaStore.duration) / 1000, currentTime: mediaStore.toMediaTime(mediaStore.currentTime),
    wave: {
      waveColor: eafStore.darkMode ? '#71808e' : '#c9d4df',
      progressColor: eafStore.darkMode ? '#3facf7' : '#007bff',
      cursorColor: "transparent", cursorWidth: 0,
      height: eafStore.waveformHeight,
      interact: false,
      fillParent: false,
      minPxPerSec: eafStore.pixelsPerSecond,
      barWidth: 2, barGap: 1, barRadius: 2, normalize: true,
    },

    onLoading: message => { loadingMessage.value = message; },
    onError: message => { error.value = message; isLoading.value = false; },
    onReady: () => {
      isLoading.value = false; isReady.value = true;
      visualization.ws?.updateProgress(mediaStore.toMediaTime(mediaStore.currentTime) / 1000);
    },

  });
};
onMounted(() => { mounted = true; initialize(); });
onUnmounted(() => { mounted = false; visualization.destroy(); });
watch(() => [props.audioUrl, props.visualizationUrl, props.peaksUrl], initialize);
watch(() => mediaStore.currentTime, ms => {
  if (visualization.ws?.getDecodedData()) visualization.ws.updateProgress(mediaStore.toMediaTime(ms) / 1000);
});
watch(() => eafStore.pixelsPerSecond, value => { if (visualization.ws?.getDecodedData()) visualization.ws.zoom(value); });
watch(() => eafStore.waveformHeight, height => visualization.ws?.setOptions({ height }));
watch(() => eafStore.darkMode, dark => visualization.ws?.setOptions({
  waveColor: dark ? '#71808e' : '#c9d4df', progressColor: dark ? '#3facf7' : '#007bff',
}));
</script>

<template>
  <div 
    class="waveform-wrapper" 
    :style="{ 
      width: timelineWidth + 'px',
      height: props.isFullScreen ? 'auto' : (eafStore.waveformHeight + 'px') 
    }"
  >
    <div v-if="error" class="waveform-loading" role="alert">{{ error }} <button type="button" @click.stop="initialize">Retry</button></div>
    <div v-else-if="isLoading" class="waveform-loading"><span>{{ loadingMessage }}</span></div>
    <div
      ref="waveformRef"
      class="waveform-container"
      :style="{ transform: `translateX(${-mediaStore.offset / 1000 * eafStore.pixelsPerSecond}px)`, width: (mediaStore.toMediaTime(mediaStore.duration) / 1000 * eafStore.pixelsPerSecond) + 'px', height: props.isFullScreen ? '100%' : (eafStore.waveformHeight + 'px') }"
      :class="{ 'waveform-hidden': isLoading || !!error }"
    ></div>
  </div>
</template>

<style scoped>
.waveform-wrapper {
  background: var(--fav-bg-waveform, #f8fafc);
  border-bottom: 1px solid var(--fav-border, #cbd5e1);
  box-sizing: border-box;
  overflow: hidden;
  position: relative;
  flex-shrink: 0;
}
.waveform-container {
  cursor: crosshair;
}
.waveform-hidden {
  visibility: hidden;
  height: 0 !important;
}
.waveform-loading {
  /* The row spans the entire recording. Anchor status to the visible viewport. */
  position: sticky;
  left: 12px;
  width: max-content;
  max-width: min(560px, 75vw);
  box-sizing: border-box;
  padding: 12px 0;
  font-size: 12px;
  color: var(--fav-text-muted, #64748b);
  font-family: sans-serif;
  white-space: normal;
  overflow-wrap: anywhere;
}
</style>

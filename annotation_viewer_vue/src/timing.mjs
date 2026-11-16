// Annotation views use EAF milliseconds; media elements use file milliseconds.
export const annotationStart = ann => ann.custom_start ?? ann.start ?? ann.referenced_annotation?.custom_start ?? ann.referenced_annotation?.start ?? 0;
export const annotationEnd = ann => ann.custom_end ?? ann.end ?? ann.referenced_annotation?.custom_end ?? ann.referenced_annotation?.end ?? 0;
export const mediaTime = (time, offset) => Math.max(0, time + offset);
export const annotationTime = (time, offset) => Math.max(0, time - offset);
export function mediaOffset(media, descriptors = []) {
  const descriptor = descriptors.find(item => item.url === media?.url);
  const offset = Number(descriptor?.offset ?? media?.offset ?? 0);
  return Number.isFinite(offset) ? offset : 0;
}

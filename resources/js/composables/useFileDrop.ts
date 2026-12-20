import { ref } from 'vue';
import { createFileDropZone } from '@/lib/fileDrag';

// A drop zone for files: `over` is true while a drag with files is above it, however many
// children it crosses. Give `listen` the zone's element. `refused` is true while the
// drag holds only files this zone can't take (when `imagesOnly`). The drag logic is in
// createFileDropZone; this only mirrors its state in refs.
export function useFileDrop(
    onFiles: (files: File[]) => void,
    options: { imagesOnly?: boolean } = {},
) {
    const over = ref(false);
    const refused = ref(false);
    const zone = createFileDropZone(onFiles, options, (state) => {
        over.value = state.over;
        refused.value = state.refused;
    });

    return { over, refused, listen: zone.listen };
}

import { ImagePlus, Upload } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { request } from '@/lib/http';
import { t } from '@/lib/i18n';

export interface MediaFile {
    name: string;
    url: string;
    size: number;
    modified_at: string;
}

export const IMAGE_TYPES = 'image/png,image/jpeg,image/gif,image/webp';

export function uploadImage(image: File): Promise<MediaFile> {
    const body = new FormData();
    body.append('image', image);

    return request<MediaFile>('/media', { method: 'POST', body });
}

/**
 * Picks a picture from the library, or uploads one into it.
 */
export function MediaPicker({ open, onOpenChange, onSelect }: { open: boolean; onOpenChange: (open: boolean) => void; onSelect: (url: string) => void }) {
    const [files, setFiles] = useState<MediaFile[] | null>(null);
    const [uploading, setUploading] = useState(false);
    const input = useRef<HTMLInputElement>(null);

    useEffect(() => {
        if (!open) {
            return;
        }
        let cancelled = false;
        request<{ files: MediaFile[] }>('/media')
            .then((data) => !cancelled && setFiles(data.files))
            .catch(() => !cancelled && setFiles([]));

        return () => {
            cancelled = true;
        };
    }, [open]);

    const choose = (url: string) => {
        onSelect(url);
        onOpenChange(false);
    };

    const upload = async (image: File) => {
        setUploading(true);
        try {
            choose((await uploadImage(image)).url);
        } catch (error) {
            toast.error((error as Error).message || t('The image could not be uploaded.'));
        } finally {
            setUploading(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-3xl">
                <DialogHeader className="flex-row items-start justify-between gap-4 pr-8">
                    <div className="space-y-1 text-left">
                        <DialogTitle>{t('Choose a picture')}</DialogTitle>
                        <DialogDescription>{t('JPEG, PNG, GIF or WebP, up to 5 MB. Around 1200 pixels wide is plenty for an email.')}</DialogDescription>
                    </div>
                    <Button type="button" variant="outline" disabled={uploading} onClick={() => input.current?.click()}>
                        <Upload className="size-4" />
                        {t('Upload')}
                    </Button>
                </DialogHeader>
                <div className="grid max-h-[60vh] grid-cols-3 gap-3 overflow-y-auto sm:grid-cols-4">
                    {files === null && Array.from({ length: 8 }, (_, index) => <Skeleton key={index} className="aspect-square w-full" />)}
                    {files?.length === 0 && (
                        <div className="col-span-full flex flex-col items-center gap-2 rounded-lg border border-dashed py-12 text-sm text-muted-foreground">
                            <ImagePlus className="size-6" />
                            {t('No pictures yet: upload the first one.')}
                        </div>
                    )}
                    {files?.map((file) => (
                        <button
                            key={file.name}
                            type="button"
                            title={file.name}
                            onClick={() => choose(file.url)}
                            className="group aspect-square overflow-hidden rounded-lg border bg-muted/40 outline-none hover:border-ring focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                        >
                            <img src={file.url} alt={file.name} loading="lazy" className="size-full object-contain transition-transform group-hover:scale-105" />
                        </button>
                    ))}
                </div>
                <input
                    ref={input}
                    type="file"
                    accept={IMAGE_TYPES}
                    className="hidden"
                    onChange={(event) => {
                        const image = event.target.files?.[0];
                        if (image) {
                            void upload(image);
                        }
                        event.target.value = '';
                    }}
                />
            </DialogContent>
        </Dialog>
    );
}

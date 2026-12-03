import { router } from '@inertiajs/react';
import { Copy, ImagePlus, Trash2, Upload } from 'lucide-react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';
import { Confirm } from '@/components/confirm';
import { DateTime } from '@/components/date-time';
import { IMAGE_TYPES, uploadImage, type MediaFile } from '@/components/media-picker';
import { Page } from '@/components/page';
import { Button } from '@/components/ui/button';
import { useViewer } from '@/hooks/use-viewer';
import { t } from '@/lib/i18n';

export default function MediaIndex({ files, canDelete }: { files: MediaFile[]; canDelete: boolean }) {
    const viewer = useViewer();
    const input = useRef<HTMLInputElement>(null);
    const [uploading, setUploading] = useState(false);
    const [deleting, setDeleting] = useState<MediaFile | null>(null);

    const upload = async (images: File[]) => {
        setUploading(true);
        const failures = (await Promise.allSettled(images.map(uploadImage))).filter((result) => result.status === 'rejected') as PromiseRejectedResult[];
        setUploading(false);
        failures.forEach((failure) => toast.error((failure.reason as Error).message || t('The image could not be uploaded.')));
        router.reload({ only: ['files'] });
    };

    const size = (bytes: number) => (bytes >= 1024 * 1024 ? `${viewer.number(Math.round((bytes / 1024 / 1024) * 10) / 10)} MB` : `${viewer.number(Math.max(1, Math.round(bytes / 1024)))} KB`);

    return (
        <Page
            title={t('Media')}
            description={t('The pictures of your messages and templates. An email shows a picture by its address, so everything here can be opened by anyone who has the address.')}
            actions={
                <Button type="button" disabled={uploading} onClick={() => input.current?.click()}>
                    <Upload className="size-4" />
                    {uploading ? t('Uploading…') : t('Upload pictures')}
                </Button>
            }
        >
            {files.length === 0 ? (
                <div className="flex flex-col items-center gap-3 rounded-xl border border-dashed py-20 text-center">
                    <ImagePlus className="size-8 text-muted-foreground" />
                    <p className="font-medium">{t('No pictures yet')}</p>
                    <p className="max-w-sm text-sm text-muted-foreground">{t('JPEG, PNG, GIF or WebP, up to 5 MB. Around 1200 pixels wide is plenty for an email.')}</p>
                </div>
            ) : (
                <ul className="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5">
                    {files.map((file) => (
                        <li key={file.name} className="group overflow-hidden rounded-xl border bg-card shadow-xs">
                            <a href={file.url} target="_blank" rel="noreferrer" className="block aspect-[4/3] bg-muted/40">
                                <img src={file.url} alt={file.name} loading="lazy" className="size-full object-contain" />
                            </a>
                            <div className="grid gap-1 border-t p-3">
                                <p className="truncate text-sm font-medium" title={file.name}>
                                    {file.name}
                                </p>
                                <p className="text-xs text-muted-foreground">
                                    {size(file.size)} · <DateTime value={file.modified_at} relative />
                                </p>
                                <div className="mt-1 flex gap-1">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        className="flex-1"
                                        onClick={() => navigator.clipboard.writeText(file.url).then(() => toast.success(t('Address copied.')))}
                                    >
                                        <Copy className="size-3.5" />
                                        {t('Copy address')}
                                    </Button>
                                    {canDelete && (
                                        <Button type="button" variant="outline" size="sm" className="px-2 text-destructive" aria-label={t('Delete :name', { name: file.name })} onClick={() => setDeleting(file)}>
                                            <Trash2 className="size-3.5" />
                                        </Button>
                                    )}
                                </div>
                            </div>
                        </li>
                    ))}
                </ul>
            )}

            <input
                ref={input}
                type="file"
                accept={IMAGE_TYPES}
                multiple
                className="hidden"
                onChange={(event) => {
                    const images = Array.from(event.target.files ?? []);
                    if (images.length > 0) {
                        void upload(images);
                    }
                    event.target.value = '';
                }}
            />

            <Confirm
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                title={t('Delete :name?', { name: deleting?.name })}
                description={t('Messages already sent that show this picture will show an empty space instead. This cannot be undone.')}
                confirmLabel={t('Delete')}
                destructive
                onConfirm={() => deleting && router.delete(`/media/${encodeURIComponent(deleting.name)}`, { preserveScroll: true, onFinish: () => setDeleting(null) })}
            />
        </Page>
    );
}

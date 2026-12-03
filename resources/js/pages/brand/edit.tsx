import { useForm } from '@inertiajs/react';
import { ImageIcon, RotateCcw, Upload } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import { EmailFrame } from '@/components/email-preview';
import { Field } from '@/components/field';
import { MediaPicker } from '@/components/media-picker';
import { Page } from '@/components/page';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { requestText } from '@/lib/http';
import { msg, t } from '@/lib/i18n';

interface Brand {
    accent: string;
    secondary: string;
    text: string;
    background: string;
    surface: string;
    font: string;
    radius: number;
    logo_url: string;
}

const colours: Array<[keyof Brand & ('accent' | 'secondary' | 'text' | 'background' | 'surface'), string, string]> = [
    ['accent', msg('Primary'), msg('Buttons, links and coloured bands.')],
    ['secondary', msg('Secondary'), msg('The second colour of the gallery templates: second bands, footers, small marks.')],
    ['text', msg('Text'), msg('Headings and paragraphs.')],
    ['background', msg('Background'), msg('Around the message.')],
    ['surface', msg('Surface'), msg('Behind the content.')],
];

const uses: Array<[string, string]> = [
    [msg('Messages written in blocks'), msg('Buttons, links, headings and corners. A message takes the kit when it is saved: one already sent stays as it went out.')],
    [msg('Gallery templates'), msg('They start from these colours; each one can then be given colours of its own before it is added.')],
    [msg('Public pages'), msg('Sign-up, confirmation, unsubscribe and the preference centre: colours, font, corners and logo.')],
    [msg('Emails of the public pages'), msg('"Confirm your subscription" and the link to the preferences.')],
];

const fontNames: Record<string, string> = { system: msg('The reader\'s system font'), arial: 'Arial', georgia: 'Georgia', verdana: 'Verdana', trebuchet: 'Trebuchet MS', courier: 'Courier New' };

export default function BrandEdit({ brand, defaults, fonts }: { brand: Brand; defaults: Brand; fonts: Array<{ key: string; stack: string }> }) {
    const form = useForm<Brand>(brand);
    const [preview, setPreview] = useState('');
    const [picking, setPicking] = useState(false);
    const [show, setShow] = useState('email');
    const errors = form.errors as Record<string, string | undefined>;

    // The sample follows the form half a second behind; a colour half typed simply leaves it as it was.
    useEffect(() => {
        let cancelled = false;
        const timer = setTimeout(() => {
            requestText('/brand/preview', { ...form.data, show })
                .then((html) => !cancelled && setPreview(html))
                .catch(() => undefined);
        }, 400);

        return () => {
            cancelled = true;
            clearTimeout(timer);
        };
    }, [form.data, show]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put('/brand', { preserveScroll: true });
    };

    return (
        <form onSubmit={submit}>
            <Page
                title={t('Brand kit')}
                description={t('Your colours, font and logo, set once: messages written in blocks, the gallery templates, the public pages and the emails they send all take them from here.')}
                actions={
                    <>
                        <Button type="button" variant="outline" onClick={() => form.setData({ ...defaults, logo_url: form.data.logo_url })}>
                            <RotateCcw className="size-4" />
                            {t('Back to the defaults')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {t('Save')}
                        </Button>
                    </>
                }
            >
                <div className="grid items-start gap-6 lg:grid-cols-5">
                    <div className="grid gap-6 lg:col-span-2">
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('Colours')}</CardTitle>
                                <CardDescription>{t('The text on buttons turns black or white by itself, whichever reads better on the primary colour.')}</CardDescription>
                            </CardHeader>
                            <CardContent className="grid gap-4">
                                {colours.map(([key, label, hint]) => (
                                    <Field key={key} label={t(label)} htmlFor={`brand-${key}`} error={errors[key]} hint={t(hint)}>
                                        <div className="flex gap-2">
                                            <input
                                                type="color"
                                                aria-label={t(label)}
                                                value={/^#[0-9a-f]{6}$/i.test(form.data[key]) ? form.data[key] : '#000000'}
                                                onChange={(event) => form.setData(key, event.target.value)}
                                                className="h-9 w-12 shrink-0 cursor-pointer rounded-md border bg-transparent p-1"
                                            />
                                            <Input id={`brand-${key}`} value={form.data[key]} maxLength={7} spellCheck={false} className="font-mono" onChange={(event) => form.setData(key, event.target.value)} />
                                        </div>
                                    </Field>
                                ))}
                            </CardContent>
                        </Card>
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('Type and shapes')}</CardTitle>
                                <CardDescription>{t('Only fonts every mail program has: a web font would not arrive.')}</CardDescription>
                            </CardHeader>
                            <CardContent className="grid gap-4">
                                <Field label={t('Font')} htmlFor="brand-font" error={errors.font}>
                                    <Select value={form.data.font} onValueChange={(value) => form.setData('font', value)}>
                                        <SelectTrigger id="brand-font" className="w-full">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {fonts.map((font) => (
                                                <SelectItem key={font.key} value={font.key}>
                                                    <span style={{ fontFamily: font.stack }}>{t(fontNames[font.key] ?? font.key)}</span>
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </Field>
                                <Field label={t('Rounded corners')} htmlFor="brand-radius" error={errors.radius}>
                                    <div className="flex items-center gap-3">
                                        <input id="brand-radius" type="range" min={0} max={32} value={form.data.radius} onChange={(event) => form.setData('radius', Number(event.target.value))} className="flex-1 accent-foreground" />
                                        <span className="w-12 text-right text-sm text-muted-foreground tabular-nums">{form.data.radius} px</span>
                                    </div>
                                </Field>
                            </CardContent>
                        </Card>
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('Logo')}</CardTitle>
                                <CardDescription>{t('At the top of the gallery templates, of the public pages and of the emails they send. Without one, the name of the organisation is written.')}</CardDescription>
                            </CardHeader>
                            <CardContent className="grid gap-4">
                                <div className="flex items-center gap-4">
                                    {/* Shown on the background colour, where it will sit. */}
                                    <div className="flex h-20 w-40 shrink-0 items-center justify-center overflow-hidden rounded-md border p-3" style={{ backgroundColor: /^#[0-9a-f]{6}$/i.test(form.data.background) ? form.data.background : undefined }}>
                                        {form.data.logo_url ? <img src={form.data.logo_url} alt="" className="max-h-full max-w-full object-contain" /> : <ImageIcon className="size-6 text-muted-foreground/60" aria-hidden />}
                                    </div>
                                    <div className="grid gap-2">
                                        <Button type="button" variant="outline" size="sm" onClick={() => setPicking(true)}>
                                            <Upload className="size-4" />
                                            {form.data.logo_url ? t('Change the logo') : t('Upload or choose a logo')}
                                        </Button>
                                        {form.data.logo_url && (
                                            <Button type="button" variant="ghost" size="sm" className="justify-start text-destructive" onClick={() => form.setData('logo_url', '')}>
                                                {t('Remove the logo')}
                                            </Button>
                                        )}
                                    </div>
                                </div>
                                <Field label={t('Address of the image')} htmlFor="brand-logo" error={errors.logo_url} hint={t('PNG or JPEG with a transparent or matching background, at least 80 pixels tall: it is shown 40 pixels tall in emails.')}>
                                    <Input id="brand-logo" type="url" value={form.data.logo_url} placeholder="https://" onChange={(event) => form.setData('logo_url', event.target.value)} />
                                </Field>
                            </CardContent>
                        </Card>
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('Where the brand kit is used')}</CardTitle>
                            </CardHeader>
                            <CardContent>
                                <ul className="grid gap-3 text-sm">
                                    {uses.map(([title, body]) => (
                                        <li key={title}>
                                            <span className="font-medium">{t(title)}</span>
                                            <span className="block text-muted-foreground">{t(body)}</span>
                                        </li>
                                    ))}
                                </ul>
                            </CardContent>
                        </Card>
                    </div>

                    <div className="grid gap-2 lg:sticky lg:top-6 lg:col-span-3">
                        <div className="flex h-9 items-center justify-between">
                            <span className="text-sm font-medium">{t('Preview')}</span>
                            <Tabs value={show} onValueChange={setShow}>
                                <TabsList>
                                    <TabsTrigger value="email">{t('A message')}</TabsTrigger>
                                    <TabsTrigger value="page">{t('The public pages')}</TabsTrigger>
                                </TabsList>
                            </Tabs>
                        </div>
                        <div className="h-[76vh] overflow-hidden rounded-xl border bg-muted/40">
                            <EmailFrame srcDoc={preview} />
                        </div>
                    </div>
                </div>
                <MediaPicker open={picking} onOpenChange={setPicking} onSelect={(url) => form.setData('logo_url', url)} />
            </Page>
        </form>
    );
}

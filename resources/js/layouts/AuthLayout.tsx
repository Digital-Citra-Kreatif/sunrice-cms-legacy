import * as React from 'react';
import { Head } from '@inertiajs/react';
import { Toaster } from '@/components/ui/sonner';
import { AppLogoIcon, useBranding } from '@/components/app/app-logo';
import { AtmosphereArt } from '@/components/app/atmosphere-art';
import { cn } from '@/lib/utils';

interface AuthLayoutProps {
    children: React.ReactNode;
    title?: string;
    description?: string;
}

export default function AuthLayout({ children, title, description }: AuthLayoutProps) {
    const brand = useBranding();
    const login = brand.login;
    // The login screen's own wording (Settings → Branding); other screens pass theirs.
    title ??= login.title;
    description ??= login.intro;
    const [firstLine, ...moreLines] = login.headline.split('\n');
    // The side panel keeps the window's height even with a short image (lg:min-h below).
    const split = login.layout !== 'centered';
    const mark = (
        <>
            <AppLogoIcon className="size-6" /> {brand.name}{brand.is_default && '.'}
        </>
    );

    return (
        <div className={cn('sunrice-shell grid min-h-svh bg-background p-4', split && 'lg:grid-cols-2 lg:gap-4')}>
            <Head title={title} />
            {split && (
                <aside className="sunrice-atmosphere relative hidden flex-col justify-between overflow-hidden rounded-xl p-10 lg:flex lg:min-h-[calc(100svh-2rem)] xl:p-14">
                    <div className="flex items-center gap-3 text-lg font-semibold tracking-tight">{mark}</div>
                    <div className="relative z-10 mt-12">
                        <p className="mb-5 text-xs font-medium tracking-[0.18em] uppercase">{login.eyebrow}</p>
                        <h2 className="max-w-md text-5xl leading-[1.08] font-medium tracking-[-0.05em] xl:text-6xl">
                            {firstLine}
                            {moreLines.map((line, i) => <React.Fragment key={i}><br /><span className="opacity-60">{line}</span></React.Fragment>)}
                        </h2>
                        <p className="mt-6 max-w-xs text-sm leading-relaxed opacity-70">{login.text}</p>
                    </div>
                    {login.image
                        ? <img src={login.image} alt="" className="relative z-10 my-4 max-h-80 w-full rounded-xl object-cover" />
                        : <AtmosphereArt className="my-4 h-72 w-full self-center xl:h-80" />}
                    <p className="relative z-10 text-xs opacity-60">{login.footer}</p>
                </aside>
            )}
            <div className="flex flex-col items-center justify-center px-4 py-12 sm:px-8">
                <div className="w-full max-w-sm">
                    <div className={cn('mb-12 flex items-center gap-2 text-lg font-semibold tracking-tight', split && 'lg:hidden')}>{mark}</div>
                    <div className="flex flex-col gap-8">
                        <div className="space-y-3">
                            {brand.tagline && <p className="text-[10px] font-semibold tracking-[0.16em] text-muted-foreground uppercase">{brand.tagline}</p>}
                            <h1 className="text-3xl font-medium tracking-[-0.04em]">{title}</h1>
                            <p className="text-sm leading-relaxed text-muted-foreground">{description}</p>
                        </div>
                        {children}
                    </div>
                </div>
            </div>
            <Toaster position="top-right" />
        </div>
    );
}

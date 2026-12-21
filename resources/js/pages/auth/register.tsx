import { login } from '@/routes';
import { store } from '@/routes/register';
import { Form, Head } from '@inertiajs/react';
import { Check } from 'lucide-react';
import { useEffect } from 'react';

import InputError from '@/components/input-error';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Separator } from '@/components/ui/separator';
import { Spinner } from '@/components/ui/spinner';
import AuthLayout from '@/layouts/auth-layout';

interface RegisterProps {
    githubEnabled?: boolean;
    gitlabEnabled?: boolean;
    copy?: App.Http.Data.RegistrationCopyData;
}

export default function Register({
    githubEnabled,
    gitlabEnabled,
    copy,
}: RegisterProps) {
    const highlights = copy?.highlights ?? [];
    const links = copy?.links ?? [];

    useEffect(() => {
        const analyticsWindow = window as Window & {
            gtag?: (...args: unknown[]) => void;
        };

        analyticsWindow.gtag?.('event', 'signup_view');
    }, []);

    const trackEvent = (event: string, method?: string) => {
        const analyticsWindow = window as Window & {
            gtag?: (...args: unknown[]) => void;
        };

        analyticsWindow.gtag?.('event', event, method ? { method } : undefined);
    };

    return (
        <AuthLayout
            title={copy?.title ?? 'Create an account'}
            description={
                copy?.description ??
                'Enter your details below to create your account'
            }
            homeHref={copy?.homeUrl ?? undefined}
        >
            <Head title="Register" />

            {highlights.length > 0 && (
                <ul className="-mt-2 space-y-2 text-sm">
                    {highlights.map((highlight) => (
                        <li key={highlight} className="flex items-start gap-2">
                            <Check className="mt-0.5 size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                            <span>{highlight}</span>
                        </li>
                    ))}
                </ul>
            )}

            {(githubEnabled || gitlabEnabled) && (
                <>
                    <div className="flex flex-col gap-2">
                        {githubEnabled && (
                            <Button
                                variant="outline"
                                className="h-10 w-full"
                                asChild
                            >
                                <a
                                    href="/auth/github/redirect"
                                    onClick={() =>
                                        trackEvent(
                                            'signup_method_select',
                                            'github',
                                        )
                                    }
                                >
                                    <svg
                                        className="size-4"
                                        viewBox="0 0 24 24"
                                        fill="currentColor"
                                    >
                                        <path d="M12 0c-6.626 0-12 5.373-12 12 0 5.302 3.438 9.8 8.207 11.387.599.111.793-.261.793-.577v-2.234c-3.338.726-4.033-1.416-4.033-1.416-.546-1.387-1.333-1.756-1.333-1.756-1.089-.745.083-.729.083-.729 1.205.084 1.839 1.237 1.839 1.237 1.07 1.834 2.807 1.304 3.492.997.107-.775.418-1.305.762-1.604-2.665-.305-5.467-1.334-5.467-5.931 0-1.311.469-2.381 1.236-3.221-.124-.303-.535-1.524.117-3.176 0 0 1.008-.322 3.301 1.23.957-.266 1.983-.399 3.003-.404 1.02.005 2.047.138 3.006.404 2.291-1.552 3.297-1.23 3.297-1.23.653 1.653.242 2.874.118 3.176.77.84 1.235 1.911 1.235 3.221 0 4.609-2.807 5.624-5.479 5.921.43.372.823 1.102.823 2.222v3.293c0 .319.192.694.801.576 4.765-1.589 8.199-6.086 8.199-11.386 0-6.627-5.373-12-12-12z" />
                                    </svg>
                                    Continue with GitHub
                                </a>
                            </Button>
                        )}
                        {gitlabEnabled && (
                            <Button
                                variant="outline"
                                className="h-10 w-full"
                                asChild
                            >
                                <a
                                    href="/auth/gitlab/redirect"
                                    onClick={() =>
                                        trackEvent(
                                            'signup_method_select',
                                            'gitlab',
                                        )
                                    }
                                >
                                    <svg
                                        className="size-4"
                                        viewBox="0 0 24 24"
                                        fill="currentColor"
                                    >
                                        <path d="M23.955 13.587l-1.342-4.135-2.664-8.189a.455.455 0 00-.867 0L16.418 9.45H7.582L4.918 1.263a.455.455 0 00-.867 0L1.386 9.45.044 13.587a.924.924 0 00.331 1.023L12 23.054l11.625-8.443a.92.92 0 00.33-1.024" />
                                    </svg>
                                    Continue with GitLab
                                </a>
                            </Button>
                        )}
                    </div>

                    <div className="relative">
                        <div className="absolute inset-0 flex items-center">
                            <Separator />
                        </div>
                        <div className="relative flex justify-center text-xs uppercase">
                            <span className="bg-white px-2 text-muted-foreground dark:bg-card">
                                or
                            </span>
                        </div>
                    </div>
                </>
            )}

            <Form
                action={store.url()}
                method="post"
                resetOnSuccess={['password', 'password_confirmation']}
                transform={(data) => ({
                    ...data,
                    password_confirmation: data.password,
                })}
                onSuccess={() => trackEvent('sign_up', 'email')}
                disableWhileProcessing
                className="flex flex-col gap-6"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-6">
                            <div className="grid gap-2">
                                <Label htmlFor="name">Name</Label>
                                <Input
                                    id="name"
                                    type="text"
                                    required
                                    autoFocus
                                    tabIndex={1}
                                    autoComplete="name"
                                    name="name"
                                    placeholder="Full name"
                                />
                                <InputError
                                    message={errors.name}
                                    className="mt-2"
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="email">Email address</Label>
                                <Input
                                    id="email"
                                    type="email"
                                    required
                                    tabIndex={2}
                                    autoComplete="email"
                                    name="email"
                                    placeholder="email@example.com"
                                />
                                <InputError message={errors.email} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="password">Password</Label>
                                <Input
                                    id="password"
                                    type="password"
                                    required
                                    tabIndex={3}
                                    autoComplete="new-password"
                                    name="password"
                                    placeholder="Password"
                                />
                                <InputError message={errors.password} />
                            </div>

                            <Button
                                type="submit"
                                className="mt-2 h-10 w-full"
                                tabIndex={4}
                                data-test="register-user-button"
                            >
                                {processing && <Spinner />}
                                Create account
                            </Button>
                        </div>

                        <div className="text-center text-muted-foreground">
                            Already have an account?{' '}
                            <TextLink href={login()} tabIndex={5}>
                                Log in
                            </TextLink>
                        </div>

                        {(links.length > 0 ||
                            copy?.termsUrl ||
                            copy?.privacyUrl) && (
                            <div className="space-y-2 text-center text-xs leading-relaxed text-muted-foreground">
                                {links.length > 0 && (
                                    <p className="flex justify-center gap-4">
                                        {links.map((link) => (
                                            <a
                                                key={link.url}
                                                href={link.url}
                                                className="underline underline-offset-4"
                                            >
                                                {link.label}
                                            </a>
                                        ))}
                                    </p>
                                )}
                                {(copy?.termsUrl || copy?.privacyUrl) && (
                                    <p>
                                        By creating an account, you agree to our{' '}
                                        {copy?.termsUrl && (
                                            <a
                                                href={copy.termsUrl}
                                                className="underline underline-offset-4"
                                            >
                                                Terms
                                            </a>
                                        )}
                                        {copy?.termsUrl &&
                                            copy?.privacyUrl &&
                                            ' and '}
                                        {copy?.privacyUrl && (
                                            <a
                                                href={copy.privacyUrl}
                                                className="underline underline-offset-4"
                                            >
                                                Privacy Policy
                                            </a>
                                        )}
                                        .
                                    </p>
                                )}
                            </div>
                        )}
                    </>
                )}
            </Form>
        </AuthLayout>
    );
}

import InputError from '@/components/input-error';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Separator } from '@/components/ui/separator';
import { Spinner } from '@/components/ui/spinner';
import AuthLayout from '@/layouts/auth-layout';
import { dashboard, register } from '@/routes';
import { email as loginEmail, store } from '@/routes/login';
import { loginOptions, login as passkeyLogin } from '@/routes/passkey';
import { request } from '@/routes/password';
import { SharedData } from '@/types';
import { Form, Head, usePage } from '@inertiajs/react';
import { UserCancelledError } from '@laravel/passkeys';
import { usePasskeyVerify } from '@laravel/passkeys/react';
import { Fingerprint } from 'lucide-react';
import { useState } from 'react';

interface LoginProps {
    status?: string;
    canResetPassword: boolean;
    canRegister: boolean;
    githubEnabled?: boolean;
    gitlabEnabled?: boolean;
    passkeysEnabled?: boolean;
    emailFirst?: boolean;
    email?: string | null;
}

export default function Login({
    status,
    canResetPassword,
    canRegister,
    githubEnabled,
    gitlabEnabled,
    passkeysEnabled = false,
    emailFirst = false,
    email = null,
}: LoginProps) {
    const { flash } = usePage<SharedData>().props;
    const [changingEmail, setChangingEmail] = useState(false);
    // When the email address is asked for first, the password step shows the confirmed address.
    const confirmedEmail = emailFirst && !changingEmail ? email : null;
    const showEmailStep = emailFirst && !confirmedEmail;
    const emailAutoComplete = passkeysEnabled ? 'email webauthn' : 'email';
    const [passkeyAttempted, setPasskeyAttempted] = useState(false);
    const [verifyingPasskey, setVerifyingPasskey] = useState(false);

    // The hook keeps isLoading on while autofill waits for a pick, so the button tracks its own state.
    const { verify, error, errorInstance, isSupported } = usePasskeyVerify({
        autofill: passkeysEnabled,
        remember: true,
        routes: {
            options: loginOptions.url(),
            submit: passkeyLogin.url(),
        },
        onSuccess: (response) => {
            window.location.assign(response.redirect ?? dashboard.url());
        },
    });

    const signInWithPasskey = async () => {
        setPasskeyAttempted(true);
        setVerifyingPasskey(true);
        await verify();
        setVerifyingPasskey(false);
    };

    // Autofill runs in the background, so only surface errors once the user asked for a passkey.
    const passkeyError =
        passkeyAttempted && !(errorInstance instanceof UserCancelledError)
            ? error
            : null;

    return (
        <AuthLayout
            title="Log in to your account"
            description="Sign in to your account to continue"
        >
            <Head title="Log in" />

            {(githubEnabled || gitlabEnabled) && (
                <>
                    <div className="flex flex-col gap-2">
                        {githubEnabled && (
                            <Button
                                variant="outline"
                                className="h-10 w-full"
                                asChild
                            >
                                <a href="/auth/github/redirect">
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
                                <a href="/auth/gitlab/redirect">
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

            {showEmailStep ? (
                <Form
                    action={loginEmail.url()}
                    method="post"
                    onSuccess={() => setChangingEmail(false)}
                    className="flex flex-col gap-6"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="email">Email address</Label>
                                <Input
                                    id="email"
                                    type="email"
                                    name="email"
                                    required
                                    autoFocus
                                    tabIndex={1}
                                    autoComplete={emailAutoComplete}
                                    defaultValue={email ?? undefined}
                                    placeholder="email@example.com"
                                />
                                <InputError message={errors.email} />
                            </div>

                            <Button
                                type="submit"
                                className="h-10 w-full"
                                tabIndex={2}
                                disabled={processing}
                                data-test="login-email-button"
                            >
                                {processing && <Spinner />}
                                Continue
                            </Button>
                        </>
                    )}
                </Form>
            ) : (
                <Form
                    action={store.url()}
                    method="post"
                    resetOnSuccess={['password']}
                    className="flex flex-col gap-6"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-5">
                                <div className="grid gap-2">
                                    <div className="flex items-center">
                                        <Label htmlFor="email">
                                            Email address
                                        </Label>
                                        {confirmedEmail && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setChangingEmail(true)
                                                }
                                                className="ml-auto text-xs text-foreground underline decoration-neutral-300 underline-offset-4 transition-colors duration-300 ease-out hover:decoration-current! dark:decoration-neutral-500"
                                                tabIndex={6}
                                            >
                                                Use a different email
                                            </button>
                                        )}
                                    </div>
                                    {confirmedEmail ? (
                                        <Input
                                            id="email"
                                            type="email"
                                            name="email"
                                            value={confirmedEmail}
                                            readOnly
                                            tabIndex={-1}
                                            autoComplete="email"
                                        />
                                    ) : (
                                        <Input
                                            id="email"
                                            type="email"
                                            name="email"
                                            required
                                            autoFocus
                                            tabIndex={1}
                                            autoComplete={emailAutoComplete}
                                            placeholder="email@example.com"
                                        />
                                    )}
                                    <InputError message={errors.email} />
                                </div>

                                <div className="grid gap-2">
                                    <div className="flex items-center">
                                        <Label htmlFor="password">
                                            Password
                                        </Label>
                                        {canResetPassword && (
                                            <TextLink
                                                href={request()}
                                                className="ml-auto text-xs"
                                                tabIndex={5}
                                            >
                                                Forgot password?
                                            </TextLink>
                                        )}
                                    </div>
                                    <Input
                                        id="password"
                                        type="password"
                                        name="password"
                                        required
                                        autoFocus={Boolean(confirmedEmail)}
                                        tabIndex={2}
                                        autoComplete="current-password"
                                        placeholder="Password"
                                    />
                                    <InputError message={errors.password} />
                                </div>
                            </div>

                            <input type="hidden" name="remember" value="1" />

                            <Button
                                type="submit"
                                className="h-10 w-full"
                                tabIndex={4}
                                disabled={processing}
                                data-test="login-button"
                            >
                                {processing && <Spinner />}
                                Log in
                            </Button>
                        </>
                    )}
                </Form>
            )}

            {passkeysEnabled && isSupported && (
                <div className="flex flex-col gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        className="h-10 w-full"
                        onClick={signInWithPasskey}
                        disabled={verifyingPasskey}
                        data-test="passkey-login-button"
                    >
                        {verifyingPasskey ? <Spinner /> : <Fingerprint />}
                        Sign in with a passkey
                    </Button>
                    <InputError
                        message={passkeyError ?? undefined}
                        className="text-center"
                    />
                </div>
            )}

            {flash?.error && (
                <div className="text-center text-sm font-medium text-red-600">
                    {flash.error}
                </div>
            )}

            {status && (
                <div className="text-center text-sm font-medium text-green-600">
                    {status}
                </div>
            )}

            {canRegister && (
                <div className="text-center text-muted-foreground">
                    Don&apos;t have an account?{' '}
                    <TextLink href={register()} tabIndex={5}>
                        Sign up
                    </TextLink>
                </div>
            )}
        </AuthLayout>
    );
}

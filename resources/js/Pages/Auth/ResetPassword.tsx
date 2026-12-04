import AuraAuthLayout from "@/Layouts/AuraAuthLayout";
import { Link, useForm } from "@inertiajs/react";
import { FormEventHandler, useState } from "react";

const LockIcon = () => (
    <svg
        className="aura-login__field-icon"
        viewBox="0 0 24 24"
        fill="none"
        stroke="currentColor"
        strokeWidth="1.6"
        strokeLinecap="round"
        strokeLinejoin="round"
        aria-hidden="true"
    >
        <rect x="4" y="10.5" width="16" height="10.5" rx="2.5" />
        <path d="M8 10.5V8a4 4 0 0 1 8 0v2.5" />
        <circle cx="12" cy="15.5" r="1" />
    </svg>
);

export default function ResetPassword({
    token,
    email,
}: {
    token: string;
    email: string;
}) {
    const [showPassword, setShowPassword] = useState(false);

    const { data, setData, post, processing, errors, reset } = useForm({
        token,
        email,
        password: "",
        password_confirmation: "",
    });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();

        post(route("password.store"), {
            onFinish: () => reset("password", "password_confirmation"),
        });
    };

    return (
        <AuraAuthLayout title="Atur Ulang Password">
            <h1 className="aura-login__title">Atur Ulang Password</h1>
            <p className="aura-login__intro">
                Buat password baru untuk akun Admin Anda.
            </p>

            <form onSubmit={submit} noValidate>
                <div className="aura-login__field">
                    <div className="aura-login__control">
                        <svg
                            className="aura-login__field-icon"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            strokeWidth="1.6"
                            strokeLinecap="round"
                            strokeLinejoin="round"
                            aria-hidden="true"
                        >
                            <rect x="3" y="5" width="18" height="14" rx="2.5" />
                            <path d="M4 7l8 6 8-6" />
                        </svg>
                        <input
                            id="email"
                            type="email"
                            name="email"
                            value={data.email}
                            className="aura-login__input"
                            placeholder="Email"
                            aria-label="Email"
                            autoComplete="username"
                            readOnly={email !== ""}
                            onChange={(e) => setData("email", e.target.value)}
                        />
                    </div>
                    {errors.email && (
                        <p className="aura-login__error">
                            {errors.email}{" "}
                            <Link
                                href={route("password.request")}
                                className="aura-login__link"
                            >
                                Minta tautan baru
                            </Link>
                        </p>
                    )}
                </div>

                <div className="aura-login__field">
                    <div className="aura-login__control">
                        <LockIcon />
                        <input
                            id="password"
                            type={showPassword ? "text" : "password"}
                            name="password"
                            value={data.password}
                            className="aura-login__input"
                            placeholder="Password baru"
                            aria-label="Password baru"
                            autoComplete="new-password"
                            autoFocus
                            onChange={(e) =>
                                setData("password", e.target.value)
                            }
                        />
                        <button
                            type="button"
                            className="aura-login__eye"
                            aria-label={
                                showPassword
                                    ? "Sembunyikan password"
                                    : "Tampilkan password"
                            }
                            onClick={() => setShowPassword((v) => !v)}
                        >
                            <svg
                                viewBox="0 0 24 24"
                                width="100%"
                                height="100%"
                                fill="none"
                                stroke="currentColor"
                                strokeWidth="1.6"
                                strokeLinecap="round"
                                strokeLinejoin="round"
                                aria-hidden="true"
                            >
                                <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z" />
                                <circle cx="12" cy="12" r="3" />
                                {showPassword && <path d="M4 4l16 16" />}
                            </svg>
                        </button>
                    </div>
                    {errors.password && (
                        <p className="aura-login__error">{errors.password}</p>
                    )}
                </div>

                <div className="aura-login__field">
                    <div className="aura-login__control">
                        <LockIcon />
                        <input
                            id="password_confirmation"
                            type={showPassword ? "text" : "password"}
                            name="password_confirmation"
                            value={data.password_confirmation}
                            className="aura-login__input"
                            placeholder="Konfirmasi password baru"
                            aria-label="Konfirmasi password baru"
                            autoComplete="new-password"
                            onChange={(e) =>
                                setData("password_confirmation", e.target.value)
                            }
                        />
                    </div>
                </div>

                <button
                    type="submit"
                    disabled={processing}
                    className="aura-login__submit"
                >
                    {processing ? "MEMPROSES..." : "SIMPAN PASSWORD"}
                </button>
            </form>

            <p className="aura-login__back">
                <Link href={route("login")} className="aura-login__link">
                    Kembali ke halaman masuk
                </Link>
            </p>
        </AuraAuthLayout>
    );
}

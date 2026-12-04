import AuraAuthLayout from "@/Layouts/AuraAuthLayout";
import { Link, useForm } from "@inertiajs/react";
import { FormEventHandler } from "react";

export default function ForgotPassword({ status }: { status?: string }) {
    const { data, setData, post, processing, errors } = useForm({
        email: "",
    });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();

        post(route("password.email"));
    };

    return (
        <AuraAuthLayout title="Lupa Password">
            <h1 className="aura-login__title">Lupa Password</h1>
            <p className="aura-login__intro">
                Masukkan email yang terdaftar pada akun Admin Anda. Kami akan
                mengirimkan tautan untuk mengatur ulang password.
            </p>

            {status && <div className="aura-login__status">{status}</div>}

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
                            autoComplete="email"
                            autoFocus
                            onChange={(e) => setData("email", e.target.value)}
                        />
                    </div>
                    {errors.email && (
                        <p className="aura-login__error">{errors.email}</p>
                    )}
                </div>

                <button
                    type="submit"
                    disabled={processing}
                    className="aura-login__submit"
                >
                    {processing ? "MEMPROSES..." : "KIRIM TAUTAN"}
                </button>
            </form>

            <p className="aura-login__note">
                Mentor dan peserta magang yang lupa password dapat menghubungi
                Admin.
            </p>

            <p className="aura-login__back">
                <Link href={route("login")} className="aura-login__link">
                    Kembali ke halaman masuk
                </Link>
            </p>
        </AuraAuthLayout>
    );
}

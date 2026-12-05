import "../../css/login.css";
import { Head } from "@inertiajs/react";
import { PropsWithChildren } from "react";
import { useAssetUrl } from "@/lib/asset";

// The same backdrop, hero and logo as the Login page (Pages/Auth/Login.tsx),
// for the other guest pages ("Lupa password?" and resetting it). Login keeps
// its own copy so its approved markup stays untouched.
const HERO_IMAGE =
    "https://images.unsplash.com/photo-1711192702535-eac61a78ecb0?q=80&w=1153&auto=format&fit=crop&ixlib=rb-4.1.0&ixid=M3wxMjA3fDB8MHxwaG90by1wYWdlfHx8fGVufDB8fHx8fA%3D%3D";

const ASSET = "images/login";

export default function AuraAuthLayout({
    title,
    children,
}: PropsWithChildren<{ title: string }>) {
    const asset = useAssetUrl();

    return (
        <>
            <Head title={title} />

            <div className="aura-login">
                <div className="aura-login__card">
                    <div className="aura-login__stage">
                        <img
                            alt=""
                            src={asset(`${ASSET}/leaf-top.png`)}
                            className="aura-login__decor aura-login__leaf-top"
                        />
                        <img
                            alt=""
                            src={asset(`${ASSET}/leaf-right.png`)}
                            className="aura-login__decor aura-login__leaf-right"
                        />

                        <div className="aura-login__hero" aria-hidden="true">
                            <img
                                alt=""
                                src={HERO_IMAGE}
                                className="aura-login__photo"
                            />
                            <div className="aura-login__veil" />
                        </div>

                        <img
                            alt=""
                            src={asset(`${ASSET}/leaf-divider.png`)}
                            className="aura-login__decor aura-login__leaf-divider"
                        />

                        <div className="aura-login__hero">
                            <div className="aura-login__brand">
                                <img
                                    alt="PTPN I"
                                    src={asset("images/logos/logo-ptpn.png")}
                                />
                                <span>ptpn1</span>
                            </div>

                            <p className="aura-login__eyebrow">
                                ABSENSI &amp; PERIZINAN MAGANG
                            </p>

                            <h2 className="aura-login__headline">
                                Bertumbuh
                                <br />
                                Bersama
                                <br />
                                Untuk Negeri
                            </h2>

                            <svg
                                className="aura-login__headline-leaf"
                                viewBox="0 0 54 86"
                                aria-hidden="true"
                            >
                                <path
                                    d="M14 4C26 16 28 34 20 46C10 38 8 18 14 4Z"
                                    fill="#e3b24a"
                                />
                                <path
                                    d="M52 44C46 70 28 84 4 82C6 58 26 44 52 44Z"
                                    fill="#6a8a48"
                                />
                            </svg>

                            <div className="aura-login__rule" />

                            <div className="aura-login__values">
                                <span>AKTIF</span>
                                <i>|</i>
                                <span>DISIPLIN</span>
                                <i>|</i>
                                <span>BERDAMPAK</span>
                            </div>
                        </div>

                        <section className="aura-login__panel">
                            <img
                                alt="Aura"
                                src={asset(`${ASSET}/aura-logo.png`)}
                                className="aura-login__logo aura-login__logo--compact"
                            />
                            <p className="aura-login__tagline">
                                Attendance &amp; Unified Records Application
                            </p>

                            {children}
                        </section>
                    </div>
                </div>
            </div>
        </>
    );
}

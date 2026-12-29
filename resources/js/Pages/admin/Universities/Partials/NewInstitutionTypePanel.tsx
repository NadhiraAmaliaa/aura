import Checkbox from "@/Components/Checkbox";
import InputError from "@/Components/InputError";
import InputLabel from "@/Components/InputLabel";
import MaterialIcon from "@/Components/MaterialIcon";
import TextInput from "@/Components/TextInput";
import { Button } from "@/Components/ui/button";
import { postJsonForm } from "@/lib/http";
import { InstitutionTypeOption } from "@/types";
import { KeyboardEvent, useState } from "react";

interface PanelData {
    name: string;
    identifier_label: string;
    uses_study_program: boolean;
}

const EMPTY: PanelData = {
    name: "",
    identifier_label: "",
    uses_study_program: false,
};

/**
 * "Jenis Institusi Baru": the inline panel behind the "+" next to Jenis
 * Institusi in the Institusi Pendidikan dialog. It lives inside the dialog's
 * form (no stacked dialog) and saves on its own through the quick-create
 * endpoint; Enter in its fields saves the panel, never the institution.
 */
export default function NewInstitutionTypePanel({
    onCancel,
    onCreated,
}: {
    onCancel: () => void;
    onCreated: (type: InstitutionTypeOption) => void;
}) {
    const [data, setData] = useState<PanelData>(EMPTY);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [message, setMessage] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    const set = <K extends keyof PanelData>(key: K, value: PanelData[K]) =>
        setData((previous) => ({ ...previous, [key]: value }));

    const save = async () => {
        if (saving) {
            return;
        }

        setSaving(true);
        setMessage(null);

        const result = await postJsonForm<InstitutionTypeOption>(
            route("admin.lookup.institution-types.store"),
            {
                name: data.name,
                identifier_label: data.identifier_label,
                uses_study_program: data.uses_study_program,
            },
        );

        setSaving(false);

        if (result.ok) {
            onCreated(result.data);
            return;
        }

        setErrors(result.errors);
        setMessage(
            Object.keys(result.errors).length === 0 ? result.message : null,
        );
    };

    const handleKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
        if (
            event.key === "Enter" &&
            event.target instanceof HTMLInputElement
        ) {
            event.preventDefault();
            void save();
        }
    };

    return (
        <div
            className="mt-3 space-y-4 rounded-lg border border-outline-variant bg-surface-container-low p-4"
            onKeyDown={handleKeyDown}
        >
            <p className="flex items-center gap-2 text-sm font-semibold text-on-surface">
                <MaterialIcon
                    name="category"
                    className="text-tertiary"
                    style={{ fontSize: "18px" }}
                />
                Jenis Institusi Baru
            </p>

            <div>
                <InputLabel htmlFor="new_type_name" value="Nama Jenis Institusi" />
                <TextInput
                    id="new_type_name"
                    className="mt-1 block w-full bg-white"
                    value={data.name}
                    maxLength={100}
                    isFocused
                    onChange={(event) => set("name", event.target.value)}
                />
                <InputError className="mt-2" message={errors.name} />
            </div>

            <div>
                <InputLabel
                    htmlFor="new_type_identifier_label"
                    value="Label Nomor Identitas"
                />
                <TextInput
                    id="new_type_identifier_label"
                    className="mt-1 block w-full bg-white"
                    value={data.identifier_label}
                    maxLength={30}
                    onChange={(event) =>
                        set("identifier_label", event.target.value)
                    }
                />
                <p className="mt-1 text-xs text-on-surface-variant">
                    Contoh: NIM, NISN, Nomor Pekerja, Nomor Registrasi.
                </p>
                <InputError
                    className="mt-2"
                    message={errors.identifier_label}
                />
            </div>

            <label className="flex items-center gap-3">
                <Checkbox
                    checked={data.uses_study_program}
                    onChange={(event) =>
                        set("uses_study_program", event.target.checked)
                    }
                />
                <span className="text-sm text-gray-700">
                    Menggunakan Program Studi/Jurusan
                </span>
            </label>

            <p className="flex gap-2 text-xs text-on-surface-variant">
                <MaterialIcon name="info" style={{ fontSize: "16px" }} />
                <span>
                    Nomor identitas peserta boleh berisi huruf dan angka,
                    maksimal 50 karakter. Angka 0 di depan tetap tersimpan.
                </span>
            </p>

            <InputError message={message ?? undefined} />

            <div className="flex justify-end gap-2">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={onCancel}
                    disabled={saving}
                >
                    Batal
                </Button>
                <Button
                    type="button"
                    variant="success"
                    size="sm"
                    onClick={() => void save()}
                    disabled={saving}
                >
                    {saving ? "Menyimpan..." : "Simpan Jenis Institusi"}
                </Button>
            </div>
        </div>
    );
}

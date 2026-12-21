import Checkbox from "@/Components/Checkbox";
import FormDialog from "@/Components/admin/FormDialog";
import InputError from "@/Components/InputError";
import InputLabel from "@/Components/InputLabel";
import MaterialIcon from "@/Components/MaterialIcon";
import TextInput from "@/Components/TextInput";
import { useForm } from "@inertiajs/react";
import { FormEventHandler, useEffect } from "react";
import type { InstitutionTypeRow } from "../Index";

interface InstitutionTypeFormData {
    name: string;
    identifier_label: string;
    uses_study_program: boolean;
    is_active: boolean;
    [key: string]: string | boolean;
}

function initialData(type?: InstitutionTypeRow): InstitutionTypeFormData {
    return {
        name: type?.name ?? "",
        identifier_label: type?.identifier_label ?? "",
        uses_study_program: type?.uses_study_program ?? false,
        is_active: type ? type.is_active : true,
    };
}

/**
 * Add or change an administrator-made institution type. Built-in types never
 * open this dialog. Only the identifier is named here; a type that uses study
 * programs calls them "Prodi/Jurusan". Whether the type uses study programs is
 * locked once it has participants (archived included) or study programs.
 */
export default function InstitutionTypeFormDialog({
    institutionType,
    open,
    onOpenChange,
}: {
    institutionType?: InstitutionTypeRow;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const isEdit = Boolean(institutionType);
    const studyProgramLocked = institutionType?.study_program_locked ?? false;

    const { data, setData, post, put, processing, errors, clearErrors } =
        useForm<InstitutionTypeFormData>(initialData(institutionType));

    useEffect(() => {
        if (open) {
            setData(initialData(institutionType));
            clearErrors();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const submit: FormEventHandler = (event) => {
        event.preventDefault();

        const options = {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        };

        if (isEdit && institutionType) {
            put(
                route("admin.universities.types.update", institutionType.id),
                options,
            );
        } else {
            post(route("admin.universities.types.store"), options);
        }
    };

    return (
        <FormDialog
            open={open}
            onOpenChange={onOpenChange}
            title={isEdit ? "Ubah Jenis Institusi" : "Tambah Jenis Institusi"}
            onSubmit={submit}
            processing={processing}
            submitLabel={isEdit ? "Simpan Perubahan" : "Tambah Jenis Institusi"}
            fitViewport
        >
            <div>
                <InputLabel htmlFor="type_name" value="Nama Jenis Institusi" />
                <TextInput
                    id="type_name"
                    className="mt-1 block w-full"
                    value={data.name}
                    maxLength={100}
                    isFocused
                    onChange={(event) => setData("name", event.target.value)}
                />
                <InputError className="mt-2" message={errors.name} />
            </div>

            <div>
                <InputLabel
                    htmlFor="type_identifier_label"
                    value="Label Nomor Identitas"
                />
                <TextInput
                    id="type_identifier_label"
                    className="mt-1 block w-full"
                    value={data.identifier_label}
                    maxLength={30}
                    onChange={(event) =>
                        setData("identifier_label", event.target.value)
                    }
                />
                <p className="mt-1 text-xs text-on-surface-variant">
                    Contoh: NIM, NISN, Nomor Pekerja, Nomor Registrasi.
                </p>
                <InputError className="mt-2" message={errors.identifier_label} />
            </div>

            <div>
                <label className="flex items-center gap-3">
                    <Checkbox
                        checked={data.uses_study_program}
                        disabled={studyProgramLocked}
                        className="disabled:opacity-50"
                        onChange={(event) =>
                            setData("uses_study_program", event.target.checked)
                        }
                    />
                    <span
                        className={
                            "text-sm " +
                            (studyProgramLocked
                                ? "text-gray-500"
                                : "text-gray-700")
                        }
                    >
                        Menggunakan Program Studi/Jurusan
                    </span>
                </label>
                {studyProgramLocked && (
                    <p className="mt-1 text-xs text-on-surface-variant">
                        Tidak dapat diubah karena jenis institusi ini sudah
                        digunakan oleh peserta (termasuk yang diarsipkan) atau
                        memiliki Program Studi/Jurusan.
                    </p>
                )}
                <InputError
                    className="mt-2"
                    message={errors.uses_study_program}
                />
            </div>

            <label className="flex items-center gap-3">
                <Checkbox
                    checked={data.is_active}
                    onChange={(event) =>
                        setData("is_active", event.target.checked)
                    }
                />
                <span className="text-sm text-gray-700">
                    Aktif (dapat dipilih untuk institusi pendidikan baru)
                </span>
            </label>

            {!isEdit && (
                <p className="flex gap-2 rounded-lg bg-surface-container-low p-3 text-xs text-on-surface-variant">
                    <MaterialIcon name="info" style={{ fontSize: "16px" }} />
                    <span>
                        Nomor identitas peserta boleh berisi huruf dan angka,
                        maksimal 50 karakter. Angka 0 di depan tetap
                        tersimpan. Pengaturan Program Studi/Jurusan terkunci
                        setelah jenis ini memiliki peserta atau Program
                        Studi/Jurusan.
                    </span>
                </p>
            )}
        </FormDialog>
    );
}

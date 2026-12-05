import Checkbox from "@/Components/Checkbox";
import FormDialog from "@/Components/admin/FormDialog";
import InputError from "@/Components/InputError";
import InputLabel from "@/Components/InputLabel";
import SelectInput from "@/Components/SelectInput";
import TextInput from "@/Components/TextInput";
import { institutionTypeLabels } from "@/lib/labels";
import { InstitutionType, University } from "@/types";
import { useForm } from "@inertiajs/react";
import { FormEventHandler, useEffect } from "react";

interface UniversityFormData {
    name: string;
    institution_type: InstitutionType | "";
    lldikti: string;
    is_active: boolean;
    [key: string]: string | boolean;
}

// A new institution starts without a type so the administrator always picks
// one: the type can't change once an intern uses the institution.
function initialData(university?: University): UniversityFormData {
    return {
        name: university?.name ?? "",
        institution_type: university?.institution_type ?? "",
        lldikti: university?.lldikti ?? "",
        is_active: university ? (university.is_active ?? true) : true,
    };
}

export default function UniversityFormDialog({
    university,
    open,
    onOpenChange,
}: {
    university?: University;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const isEdit = Boolean(university);

    // Interns (archived included) lock the type: their identifier, NIM or
    // NISN, depends on it. The server enforces the same rule.
    const typeLocked = (university?.all_interns_count ?? 0) > 0;

    const { data, setData, post, put, processing, errors, clearErrors } =
        useForm<UniversityFormData>(initialData(university));

    useEffect(() => {
        if (open) {
            setData(initialData(university));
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

        if (isEdit && university) {
            put(route("admin.universities.update", university.id), options);
        } else {
            post(route("admin.universities.store"), options);
        }
    };

    return (
        <FormDialog
            open={open}
            onOpenChange={onOpenChange}
            title={
                isEdit
                    ? "Ubah Institusi Pendidikan"
                    : "Tambah Institusi Pendidikan"
            }
            onSubmit={submit}
            processing={processing}
            submitLabel={
                isEdit ? "Simpan Perubahan" : "Tambah Institusi Pendidikan"
            }
        >
            <div>
                <InputLabel htmlFor="name" value="Nama Institusi Pendidikan" />
                <TextInput
                    id="name"
                    className="mt-1 block w-full"
                    value={data.name}
                    isFocused
                    onChange={(event) => setData("name", event.target.value)}
                />
                <InputError className="mt-2" message={errors.name} />
            </div>

            <div>
                <InputLabel htmlFor="institution_type" value="Jenis Institusi" />
                <SelectInput
                    id="institution_type"
                    className="mt-1 block w-full disabled:cursor-not-allowed disabled:bg-surface-container-low disabled:text-on-surface-variant"
                    value={data.institution_type}
                    disabled={typeLocked}
                    onChange={(event) =>
                        setData(
                            "institution_type",
                            event.target.value as InstitutionType | "",
                        )
                    }
                >
                    <option value="">Pilih jenis institusi</option>
                    {(
                        Object.keys(institutionTypeLabels) as InstitutionType[]
                    ).map((type) => (
                        <option key={type} value={type}>
                            {institutionTypeLabels[type]}
                        </option>
                    ))}
                </SelectInput>
                {typeLocked && (
                    <p className="mt-1 text-xs text-on-surface-variant">
                        Jenis institusi tidak dapat diubah karena sudah
                        digunakan oleh peserta.
                    </p>
                )}
                <InputError className="mt-2" message={errors.institution_type} />
            </div>

            {data.institution_type === "perguruan_tinggi" && (
                <div>
                    <InputLabel htmlFor="lldikti" value="LLDikti (opsional)" />
                    <TextInput
                        id="lldikti"
                        className="mt-1 block w-full"
                        value={data.lldikti}
                        onChange={(event) =>
                            setData("lldikti", event.target.value)
                        }
                    />
                    <InputError className="mt-2" message={errors.lldikti} />
                </div>
            )}

            <label className="flex items-center gap-3">
                <Checkbox
                    checked={data.is_active}
                    onChange={(event) =>
                        setData("is_active", event.target.checked)
                    }
                />
                <span className="text-sm text-gray-700">
                    Aktif (tersedia untuk dipilih saat menambah peserta)
                </span>
            </label>
            <InputError className="mt-2" message={errors.is_active} />
        </FormDialog>
    );
}

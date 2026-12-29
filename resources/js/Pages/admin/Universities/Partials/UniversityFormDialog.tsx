import Checkbox from "@/Components/Checkbox";
import FormDialog from "@/Components/admin/FormDialog";
import InputError from "@/Components/InputError";
import InputLabel from "@/Components/InputLabel";
import MaterialIcon from "@/Components/MaterialIcon";
import SelectInput from "@/Components/SelectInput";
import TextInput from "@/Components/TextInput";
import { HIGHER_EDUCATION_TYPE } from "@/lib/labels";
import { InstitutionType, InstitutionTypeOption, University } from "@/types";
import { useForm } from "@inertiajs/react";
import { FormEventHandler, useEffect, useState } from "react";
import NewInstitutionTypePanel from "./NewInstitutionTypePanel";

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
    institutionTypes,
    open,
    onOpenChange,
}: {
    university?: University;
    institutionTypes: InstitutionTypeOption[];
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const isEdit = Boolean(university);

    // Interns (archived included) lock the type: their identifier depends on
    // it. The server enforces the same rule.
    const typeLocked = (university?.all_interns_count ?? 0) > 0;

    const { data, setData, post, put, processing, errors, clearErrors } =
        useForm<UniversityFormData>(initialData(university));

    // Types added with "+" join the list until the page reloads its props.
    const [types, setTypes] = useState(institutionTypes);
    const [addingType, setAddingType] = useState(false);

    useEffect(() => {
        if (open) {
            setData(initialData(university));
            clearErrors();
            setTypes(institutionTypes);
            setAddingType(false);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    // Active types are offered; an institution keeps its current type even
    // after that type has been deactivated.
    const options = types.filter(
        (type) => type.is_active || type.code === university?.institution_type,
    );

    const submit: FormEventHandler = (event) => {
        event.preventDefault();

        if (addingType) {
            return;
        }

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

    const handleTypeCreated = (type: InstitutionTypeOption) => {
        setTypes((previous) => [...previous, type]);
        setData("institution_type", type.code);
        clearErrors("institution_type");
        setAddingType(false);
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
            processing={processing || addingType}
            submitLabel={
                isEdit ? "Simpan Perubahan" : "Tambah Institusi Pendidikan"
            }
            fitViewport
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
                <div className="flex items-start gap-2">
                    <SelectInput
                        id="institution_type"
                        className="mt-1 block w-full disabled:cursor-not-allowed disabled:bg-surface-container-low disabled:text-on-surface-variant"
                        value={data.institution_type}
                        disabled={typeLocked || addingType}
                        onChange={(event) =>
                            setData("institution_type", event.target.value)
                        }
                    >
                        <option value="">Pilih jenis institusi</option>
                        {options.map((type) => (
                            <option key={type.code} value={type.code}>
                                {type.is_active
                                    ? type.name
                                    : `${type.name} (nonaktif)`}
                            </option>
                        ))}
                    </SelectInput>
                    {!typeLocked && (
                        <button
                            type="button"
                            aria-label="Tambah jenis institusi"
                            title="Tambah jenis institusi"
                            aria-expanded={addingType}
                            disabled={addingType}
                            onClick={() => setAddingType(true)}
                            className={
                                "mt-1 inline-flex h-[42px] w-[42px] shrink-0 items-center justify-center rounded-md border text-green-700 shadow-sm transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-primary " +
                                (addingType
                                    ? "border-green-600 bg-green-50"
                                    : "border-gray-300 bg-white hover:bg-green-50")
                            }
                        >
                            <MaterialIcon name="add" style={{ fontSize: "22px" }} />
                        </button>
                    )}
                </div>
                {typeLocked && (
                    <p className="mt-1 text-xs text-on-surface-variant">
                        Jenis institusi tidak dapat diubah karena sudah
                        digunakan oleh peserta.
                    </p>
                )}
                {!typeLocked && !addingType && (
                    <p className="mt-1 text-xs text-on-surface-variant">
                        Jenis yang dibutuhkan belum ada? Tambahkan dengan
                        tombol +.
                    </p>
                )}
                <InputError className="mt-2" message={errors.institution_type} />

                {addingType && (
                    <NewInstitutionTypePanel
                        onCancel={() => setAddingType(false)}
                        onCreated={handleTypeCreated}
                    />
                )}
            </div>

            {data.institution_type === HIGHER_EDUCATION_TYPE && (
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

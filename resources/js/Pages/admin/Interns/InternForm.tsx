import Autocomplete, {
    AutocompleteCreateAction,
    AutocompleteOption,
} from "@/Components/Autocomplete";
import InputError from "@/Components/InputError";
import InputLabel from "@/Components/InputLabel";
import MaterialIcon from "@/Components/MaterialIcon";
import PrimaryButton from "@/Components/PrimaryButton";
import SelectInput from "@/Components/SelectInput";
import TextInput from "@/Components/TextInput";
import { postJson } from "@/lib/http";
import {
    findInstitutionType,
    identifierLabelOf,
    SCHOOL_TYPE,
    studyProgramLabelOf,
    usesStudyProgram,
} from "@/lib/labels";
import {
    InstitutionType,
    InstitutionTypeOption,
    Intern,
    InternProgram,
} from "@/types";
import { Link, useForm } from "@inertiajs/react";
import { FormEventHandler, useRef, useState } from "react";

interface InternFormData {
    name: string;
    password: string;
    password_confirmation: string;
    intern_program_id: string;
    university_id: number | string;
    study_program_id: number | string;
    division_id: number | string;
    nim: string;
    start_date: string;
    end_date: string;
    [key: string]: string | number | boolean;
}

export default function InternForm({
    programs,
    institutionTypes,
    intern,
}: {
    programs: InternProgram[];
    institutionTypes: InstitutionTypeOption[];
    intern?: Intern;
}) {
    const isEdit = Boolean(intern);

    const [showPassword, setShowPassword] = useState(false);
    const [showPasswordConfirmation, setShowPasswordConfirmation] =
        useState(false);

    const { data, setData, post, put, processing, errors } =
        useForm<InternFormData>({
            name: intern?.user?.name ?? "",
            password: "",
            password_confirmation: "",
            intern_program_id: intern?.intern_program_id
                ? String(intern.intern_program_id)
                : "",
            university_id: intern?.university_id ?? "",
            study_program_id: intern?.study_program_id ?? "",
            division_id: intern?.division_id ?? "",
            nim: intern?.nim ?? "",
            start_date: intern?.start_date ?? "",
            end_date: intern?.end_date ?? "",
        });

    // The end date may not precede the start date. A cleared field keeps the
    // registered date when editing, so the check uses the effective dates.
    const endDateRef = useRef<{ focus: () => void }>(null);
    const effectiveStartDate = data.start_date || intern?.start_date || "";
    const effectiveEndDate = data.end_date || intern?.end_date || "";
    const endBeforeStart =
        effectiveStartDate !== "" &&
        effectiveEndDate !== "" &&
        effectiveEndDate < effectiveStartDate;

    // The selected institution's type (Jenis Institusi) names the identifier
    // and the study program, says whether there is a study program at all,
    // and sets the identifier rules (ten digits at a Sekolah). Without an
    // institution the generic names are shown.
    const [institutionType, setInstitutionType] =
        useState<InstitutionType | null>(
            intern?.university_ref?.institution_type ?? null,
        );
    const selectedType = findInstitutionType(institutionTypes, institutionType);
    const isSchool = institutionType === SCHOOL_TYPE;
    const identifier = identifierLabelOf(selectedType);
    const showsStudyProgram = usesStudyProgram(selectedType);
    const programLabel = studyProgramLabelOf(selectedType);
    const programNoun = programLabel.toLowerCase();

    // Display names for the autocomplete fields when editing. The relation
    // names are preferred, falling back to the denormalised text columns.
    const universityDisplay =
        intern?.university_ref?.name ?? intern?.university ?? "";
    const studyProgramDisplay =
        intern?.study_program?.name ?? intern?.major ?? "";

    // The registered institution (ids may arrive as strings from SQL Server).
    const isRegisteredInstitution = (id: number | string) =>
        intern?.university_id != null &&
        String(id) === String(intern.university_id);
    const divisionDisplay =
        intern?.division_ref?.name ?? intern?.division ?? "";

    const handleUniversity = (option: AutocompleteOption | null) => {
        setData((previous) => ({
            ...previous,
            university_id: option ? option.id : "",
            // Changing the institution invalidates the chosen study program;
            // going back to the registered one restores the registered
            // program, which is what the study program field then shows. An
            // institution whose type has no study programs keeps none.
            study_program_id:
                option &&
                isRegisteredInstitution(option.id) &&
                usesStudyProgram(
                    findInstitutionType(institutionTypes, option.institution_type),
                )
                    ? (intern?.study_program_id ?? "")
                    : "",
        }));
        setInstitutionType(option?.institution_type ?? null);
    };

    const handleStudyProgram = (option: AutocompleteOption | null) => {
        setData("study_program_id", option ? option.id : "");
    };

    const handleDivision = (option: AutocompleteOption | null) => {
        setData("division_id", option ? option.id : "");
    };

    // Quick-create a missing institution from the autocomplete, with one row
    // per active institution type. The created option, with its type, is
    // returned so the Autocomplete selects it immediately (which also resets
    // the study program via handleUniversity).
    const institutionCreateActions: AutocompleteCreateAction[] =
        institutionTypes
            .filter((type) => type.is_active)
            .map((type) => ({
                label: (name) => `Tambah "${name}" sebagai ${type.name}`,
                onCreate: (name) =>
                    postJson(route("admin.lookup.universities.store"), {
                        name,
                        institution_type: type.code,
                    }),
            }));

    // Quick-create a study program (or major) under the currently selected
    // institution. A study program must always belong to an institution.
    const createStudyProgram = async (
        name: string,
    ): Promise<AutocompleteOption | null> => {
        if (!data.university_id) {
            return null;
        }

        return postJson(route("admin.lookup.study-programs.store"), {
            name,
            university_id: data.university_id,
        });
    };

    // Quick-create a division from the autocomplete when it is missing. The
    // created option is returned so the Autocomplete selects it immediately.
    const createDivision = async (
        name: string,
    ): Promise<AutocompleteOption | null> => {
        return postJson(route("admin.lookup.divisions.store"), { name });
    };

    const submit: FormEventHandler = (e) => {
        e.preventDefault();

        if (endBeforeStart) {
            endDateRef.current?.focus();
            return;
        }

        if (isEdit && intern) {
            put(route("admin.interns.update", intern.id));
        } else {
            post(route("admin.interns.store"));
        }
    };

    return (
        <form onSubmit={submit} className="space-y-8">
            <section>
                <h3 className="mb-4 text-base font-semibold text-gray-800">
                    Akun Pengguna
                </h3>
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <InputLabel htmlFor="name" value="Nama Lengkap" />
                        <TextInput
                            id="name"
                            className="mt-1 block w-full"
                            value={data.name}
                            onChange={(e) => setData("name", e.target.value)}
                        />
                        <InputError className="mt-2" message={errors.name} />
                    </div>
                    <div>
                        <InputLabel htmlFor="username" value="Username" />
                        <TextInput
                            id="username"
                            className="mt-1 block w-full cursor-not-allowed bg-surface-container-low text-on-surface-variant"
                            value={data.nim}
                            readOnly
                            tabIndex={-1}
                            placeholder={`Mengikuti ${identifier}`}
                        />
                        <p className="mt-1 text-xs text-on-surface-variant">
                            Username otomatis mengikuti {identifier} peserta.
                        </p>
                    </div>
                    <div>
                        <InputLabel
                            htmlFor="password"
                            value={
                                isEdit
                                    ? "Kata Sandi Baru (opsional)"
                                    : "Kata Sandi"
                            }
                        />
                        <div className="relative mt-1">
                            <TextInput
                                id="password"
                                type={showPassword ? "text" : "password"}
                                className="block w-full pr-10"
                                value={data.password}
                                autoComplete="new-password"
                                onChange={(e) =>
                                    setData("password", e.target.value)
                                }
                            />
                            <button
                                type="button"
                                onClick={() => setShowPassword((prev) => !prev)}
                                aria-label={
                                    showPassword
                                        ? "Sembunyikan kata sandi"
                                        : "Tampilkan kata sandi"
                                }
                                className="absolute inset-y-0 right-0 flex items-center pr-3 text-on-surface-variant transition-colors hover:text-primary"
                            >
                                <MaterialIcon
                                    name={
                                        showPassword
                                            ? "visibility_off"
                                            : "visibility"
                                    }
                                    style={{ fontSize: 20 }}
                                />
                            </button>
                        </div>
                        <InputError
                            className="mt-2"
                            message={errors.password}
                        />
                    </div>
                    <div>
                        <InputLabel
                            htmlFor="password_confirmation"
                            value="Konfirmasi Kata Sandi"
                        />
                        <div className="relative mt-1">
                            <TextInput
                                id="password_confirmation"
                                type={
                                    showPasswordConfirmation
                                        ? "text"
                                        : "password"
                                }
                                className="block w-full pr-10"
                                value={data.password_confirmation}
                                autoComplete="new-password"
                                onChange={(e) =>
                                    setData(
                                        "password_confirmation",
                                        e.target.value,
                                    )
                                }
                            />
                            <button
                                type="button"
                                onClick={() =>
                                    setShowPasswordConfirmation((prev) => !prev)
                                }
                                aria-label={
                                    showPasswordConfirmation
                                        ? "Sembunyikan kata sandi"
                                        : "Tampilkan kata sandi"
                                }
                                className="absolute inset-y-0 right-0 flex items-center pr-3 text-on-surface-variant transition-colors hover:text-primary"
                            >
                                <MaterialIcon
                                    name={
                                        showPasswordConfirmation
                                            ? "visibility_off"
                                            : "visibility"
                                    }
                                    style={{ fontSize: 20 }}
                                />
                            </button>
                        </div>
                    </div>
                </div>
            </section>

            <section>
                <h3 className="mb-4 text-base font-semibold text-gray-800">
                    Data Magang
                </h3>
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <InputLabel
                            htmlFor="intern_program_id"
                            value="Program Magang"
                        />
                        <SelectInput
                            id="intern_program_id"
                            className="mt-1 block w-full"
                            value={data.intern_program_id}
                            onChange={(e) =>
                                setData("intern_program_id", e.target.value)
                            }
                        >
                            <option value="">Pilih program</option>
                            {programs.map((program) => (
                                <option key={program.id} value={program.id}>
                                    {program.name}
                                </option>
                            ))}
                        </SelectInput>
                        <InputError
                            className="mt-2"
                            message={errors.intern_program_id}
                        />
                    </div>
                    <div>
                        <InputLabel
                            htmlFor="university_id"
                            value="Institusi Pendidikan"
                        />
                        <div className="mt-1">
                            <Autocomplete
                                id="university_id"
                                url={route("lookup.universities")}
                                value={data.university_id}
                                displayValue={universityDisplay}
                                placeholder="Cari institusi pendidikan..."
                                onSelect={handleUniversity}
                                createActions={institutionCreateActions}
                            />
                        </div>
                        <InputError
                            className="mt-2"
                            message={errors.university_id}
                        />
                    </div>
                    <div>
                        <InputLabel htmlFor="nim" value={identifier} />
                        <TextInput
                            id="nim"
                            className="mt-1 block w-full"
                            value={data.nim}
                            inputMode={isSchool ? "numeric" : undefined}
                            maxLength={isSchool ? 10 : undefined}
                            onChange={(e) => setData("nim", e.target.value)}
                        />
                        <InputError className="mt-2" message={errors.nim} />
                    </div>
                    {/* Hidden when the institution's type has no study
                        programs; the server then stores none. */}
                    {showsStudyProgram && (
                        <div>
                            <InputLabel
                                htmlFor="study_program_id"
                                value={programLabel}
                            />
                            <div className="mt-1">
                                {/* A new institution starts the field afresh, so neither
                                    the text nor the suggestions of another
                                    institution's programs remain. */}
                                <Autocomplete
                                    key={String(data.university_id)}
                                    id="study_program_id"
                                    url={route("admin.lookup.study-programs")}
                                    value={data.study_program_id}
                                    displayValue={
                                        isRegisteredInstitution(data.university_id)
                                            ? studyProgramDisplay
                                            : ""
                                    }
                                    params={{ university_id: data.university_id }}
                                    disabled={!data.university_id}
                                    placeholder={
                                        data.university_id
                                            ? `Cari ${programNoun}...`
                                            : "Pilih institusi pendidikan dahulu"
                                    }
                                    onSelect={handleStudyProgram}
                                    onCreate={createStudyProgram}
                                    createLabel={`Tambah ${programNoun}`}
                                />
                            </div>
                            <InputError
                                className="mt-2"
                                message={errors.study_program_id}
                            />
                        </div>
                    )}
                    <div>
                        <InputLabel htmlFor="division_id" value="Divisi" />
                        <div className="mt-1">
                            <Autocomplete
                                id="division_id"
                                url={route("admin.lookup.divisions")}
                                value={data.division_id}
                                displayValue={divisionDisplay}
                                placeholder="Cari divisi..."
                                onSelect={handleDivision}
                                onCreate={createDivision}
                                createLabel="Tambah divisi"
                            />
                        </div>
                        <InputError
                            className="mt-2"
                            message={errors.division_id}
                        />
                    </div>
                    <div>
                        <InputLabel
                            htmlFor="start_date"
                            value="Tanggal Mulai"
                        />
                        <TextInput
                            id="start_date"
                            type="date"
                            className="mt-1 block w-full"
                            value={data.start_date}
                            onChange={(e) =>
                                setData("start_date", e.target.value)
                            }
                        />
                        <InputError
                            className="mt-2"
                            message={errors.start_date}
                        />
                    </div>
                    <div>
                        <InputLabel
                            htmlFor="end_date"
                            value="Tanggal Selesai"
                        />
                        <TextInput
                            id="end_date"
                            type="date"
                            ref={endDateRef}
                            className="mt-1 block w-full"
                            value={data.end_date}
                            min={effectiveStartDate || undefined}
                            aria-invalid={endBeforeStart || undefined}
                            onChange={(e) =>
                                setData("end_date", e.target.value)
                            }
                        />
                        <InputError
                            className="mt-2"
                            message={
                                endBeforeStart
                                    ? "Tanggal selesai tidak boleh sebelum tanggal mulai. Pilih tanggal selesai yang valid."
                                    : errors.end_date
                            }
                        />
                    </div>
                </div>
            </section>

            <div className="flex items-center justify-end gap-3">
                <Link
                    href={route("admin.interns.index")}
                    className="rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 transition hover:bg-gray-50"
                >
                    Batal
                </Link>
                <PrimaryButton disabled={processing}>
                    {isEdit ? "Simpan Perubahan" : "Tambah Peserta"}
                </PrimaryButton>
            </div>
        </form>
    );
}

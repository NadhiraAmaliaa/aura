import ActionButton from "@/Components/admin/ActionButton";
import ArchivedCount from "@/Components/admin/ArchivedCount";
import ConfirmDeleteDialog from "@/Components/admin/ConfirmDeleteDialog";
import DataTable, { Column } from "@/Components/admin/DataTable";
import FilterCard, {
    FilterField,
    filterControlClass,
} from "@/Components/admin/FilterCard";
import PageHeader from "@/Components/admin/PageHeader";
import RowActions, { IconAction } from "@/Components/admin/RowActions";
import StatusBadge from "@/Components/admin/StatusBadge";
import TableCard from "@/Components/admin/TableCard";
import TableFooter from "@/Components/admin/TableFooter";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { findInstitutionType } from "@/lib/labels";
import { InstitutionTypeOption, Paginated, University } from "@/types";
import { Head, Link, router } from "@inertiajs/react";
import { useState } from "react";
import UniversityFormDialog from "./Partials/UniversityFormDialog";

// interns_count (the Peserta number) leaves archived interns out;
// all_interns_count includes them, decides whether the university can be
// deleted or its type changed, and gives the "N diarsipkan" line under the
// number.
type UniversityRow = University & {
    interns_count: number;
    all_interns_count: number;
    study_programs_count: number;
};

interface Filters {
    search: string;
    status: string;
    type: string;
}

export default function Index({
    universities,
    institutionTypes,
    filters,
}: {
    universities: Paginated<UniversityRow>;
    institutionTypes: InstitutionTypeOption[];
    filters: Filters;
}) {
    const [search, setSearch] = useState(filters.search ?? "");
    const [status, setStatus] = useState(filters.status ?? "");
    const [type, setType] = useState(filters.type ?? "");

    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<UniversityRow | null>(null);
    const [deleteOpen, setDeleteOpen] = useState(false);
    const [deleting, setDeleting] = useState<UniversityRow | null>(null);

    const applyFilters = (next: Partial<Filters>) => {
        router.get(
            route("admin.universities.index"),
            {
                search: next.search ?? search,
                status: next.status ?? status,
                type: next.type ?? type,
            },
            { preserveState: true, replace: true },
        );
    };

    const openCreate = () => {
        setEditing(null);
        setFormOpen(true);
    };

    const openEdit = (university: UniversityRow) => {
        setEditing(university);
        setFormOpen(true);
    };

    const openDelete = (university: UniversityRow) => {
        setDeleting(university);
        setDeleteOpen(true);
    };

    const typeOf = (university: UniversityRow) =>
        findInstitutionType(institutionTypes, university.institution_type);

    const isUsed = (university: UniversityRow) =>
        university.all_interns_count > 0 || university.study_programs_count > 0;

    const columns: Column<UniversityRow>[] = [
        {
            header: "Nama",
            cell: (university) => (
                <span className="font-semibold text-on-surface">
                    {university.name}
                </span>
            ),
        },
        {
            header: "Jenis Institusi",
            cell: (university) =>
                typeOf(university)?.name ?? university.institution_type ?? "-",
        },
        {
            header: "Prodi/Jurusan",
            align: "center",
            // A type without study programs shows that instead of a count.
            cell: (university) =>
                typeOf(university)?.uses_study_program === false &&
                university.study_programs_count === 0 ? (
                    <StatusBadge tone="neutral">Tidak digunakan</StatusBadge>
                ) : (
                    <Link
                        href={route("admin.study-programs.index", {
                            university_id: university.id,
                        })}
                        className="font-semibold text-tertiary hover:underline"
                    >
                        {university.study_programs_count}
                    </Link>
                ),
        },
        {
            header: "Peserta",
            align: "center",
            cell: (university) => (
                <>
                    {university.interns_count}
                    <ArchivedCount counts={university} />
                </>
            ),
        },
        {
            header: "Status",
            align: "center",
            cell: (university) =>
                university.is_active ? (
                    <StatusBadge tone="success">Aktif</StatusBadge>
                ) : (
                    <StatusBadge tone="neutral">Nonaktif</StatusBadge>
                ),
        },
        {
            header: "Aksi",
            align: "center",
            cell: (university) => (
                <RowActions>
                    <IconAction
                        icon="edit"
                        label="Ubah institusi pendidikan"
                        tone="edit"
                        onClick={() => openEdit(university)}
                    />
                    <IconAction
                        icon="delete"
                        label="Hapus institusi pendidikan"
                        tone="delete"
                        disabled={isUsed(university)}
                        onClick={() => openDelete(university)}
                    />
                </RowActions>
            ),
        },
    ];

    return (
        <AuthenticatedLayout
            header={
                <PageHeader title="Institusi Pendidikan">
                    <ActionButton
                        label="Kelola Jenis Institusi"
                        icon="category"
                        tone="blue"
                        href={route("admin.universities.types.index")}
                    />
                    <ActionButton label="Tambah" onClick={openCreate} />
                </PageHeader>
            }
        >
            <Head title="Institusi Pendidikan" />

            <FilterCard
                onSubmit={(event) => {
                    event.preventDefault();
                    applyFilters({});
                }}
                actions={
                    <button
                        type="submit"
                        className="inline-flex h-10 items-center rounded-lg bg-primary px-5 text-sm font-semibold text-white transition hover:bg-primary/90"
                    >
                        Cari
                    </button>
                }
            >
                <FilterField
                    label="Cari nama institusi pendidikan"
                    htmlFor="search"
                >
                    <input
                        id="search"
                        type="text"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder="Ketik nama lalu tekan Enter..."
                        className={filterControlClass}
                    />
                </FilterField>

                <FilterField label="Jenis Institusi" htmlFor="type">
                    <select
                        id="type"
                        value={type}
                        onChange={(event) => {
                            setType(event.target.value);
                            applyFilters({ type: event.target.value });
                        }}
                        className={filterControlClass}
                    >
                        <option value="">Semua</option>
                        {institutionTypes.map((option) => (
                            <option key={option.code} value={option.code}>
                                {option.is_active
                                    ? option.name
                                    : `${option.name} (nonaktif)`}
                            </option>
                        ))}
                    </select>
                </FilterField>

                <FilterField label="Status" htmlFor="status">
                    <select
                        id="status"
                        value={status}
                        onChange={(event) => {
                            setStatus(event.target.value);
                            applyFilters({ status: event.target.value });
                        }}
                        className={filterControlClass}
                    >
                        <option value="">Semua</option>
                        <option value="active">Aktif</option>
                        <option value="inactive">Nonaktif</option>
                    </select>
                </FilterField>
            </FilterCard>

            <TableCard>
                <DataTable
                    columns={columns}
                    rows={universities.data}
                    getRowKey={(university) => university.id}
                    emptyIcon="school"
                    emptyText="Tidak ada institusi pendidikan yang cocok."
                />

                <TableFooter
                    from={universities.from}
                    to={universities.to}
                    total={universities.total}
                    links={universities.links}
                />
            </TableCard>

            <UniversityFormDialog
                university={editing ?? undefined}
                institutionTypes={institutionTypes}
                open={formOpen}
                onOpenChange={setFormOpen}
            />

            <ConfirmDeleteDialog
                open={deleteOpen}
                onOpenChange={setDeleteOpen}
                title="Hapus institusi pendidikan ini?"
                description={
                    <>
                        Institusi pendidikan{" "}
                        <span className="font-semibold text-foreground">
                            {deleting?.name}
                        </span>{" "}
                        akan dihapus permanen.
                    </>
                }
                deleteUrl={
                    deleting
                        ? route("admin.universities.destroy", deleting.id)
                        : null
                }
            />
        </AuthenticatedLayout>
    );
}

import ActionButton from "@/Components/admin/ActionButton";
import ArchivedCount from "@/Components/admin/ArchivedCount";
import ClientTableFooter from "@/Components/admin/ClientTableFooter";
import ConfirmDeleteDialog from "@/Components/admin/ConfirmDeleteDialog";
import DataTable, { Column } from "@/Components/admin/DataTable";
import PageHeader from "@/Components/admin/PageHeader";
import RowActions, { IconAction } from "@/Components/admin/RowActions";
import StatusBadge from "@/Components/admin/StatusBadge";
import TableCard from "@/Components/admin/TableCard";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { InstitutionTypeOption } from "@/types";
import { Head, Link } from "@inertiajs/react";
import { useState } from "react";
import InstitutionTypeFormDialog from "./Partials/InstitutionTypeFormDialog";

// interns_count (the Peserta number) leaves archived participants out;
// all_interns_count includes them. study_program_locked and deletable come
// from the server, which enforces the same rules.
export type InstitutionTypeRow = InstitutionTypeOption & {
    universities_count: number;
    interns_count: number;
    all_interns_count: number;
    study_programs_count: number;
    study_program_locked: boolean;
    deletable: boolean;
};

const SYSTEM_EDIT = "Jenis institusi bawaan tidak dapat diubah";
const SYSTEM_DELETE = "Jenis institusi bawaan tidak dapat dihapus";
const IN_USE_DELETE =
    "Jenis institusi masih digunakan oleh institusi pendidikan, sehingga tidak dapat dihapus";

/**
 * Jenis Institusi, opened from Institusi Pendidikan ("Kelola Jenis
 * Institusi"). The built-in Perguruan Tinggi and Sekolah are read-only: they
 * carry the Sistem badge and their actions are disabled.
 */
export default function Index({
    institutionTypes,
}: {
    institutionTypes: InstitutionTypeRow[];
}) {
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<InstitutionTypeRow | null>(null);
    const [deleteOpen, setDeleteOpen] = useState(false);
    const [deleting, setDeleting] = useState<InstitutionTypeRow | null>(null);

    const openCreate = () => {
        setEditing(null);
        setFormOpen(true);
    };

    const openEdit = (type: InstitutionTypeRow) => {
        setEditing(type);
        setFormOpen(true);
    };

    const openDelete = (type: InstitutionTypeRow) => {
        setDeleting(type);
        setDeleteOpen(true);
    };

    const deleteHint = (type: InstitutionTypeRow) =>
        type.is_system ? SYSTEM_DELETE : IN_USE_DELETE;

    const columns: Column<InstitutionTypeRow>[] = [
        {
            header: "Nama",
            cell: (type) => (
                <span className="inline-flex flex-wrap items-center gap-2">
                    <span className="font-semibold text-on-surface">
                        {type.name}
                    </span>
                    {type.is_system && (
                        <StatusBadge tone="info">Sistem</StatusBadge>
                    )}
                </span>
            ),
        },
        {
            header: "Label Nomor Identitas",
            cell: (type) => type.identifier_label,
        },
        {
            // Required when the type uses study programs, otherwise hidden
            // from the participant form.
            header: "Prodi/Jurusan",
            cell: (type) =>
                type.uses_study_program ? (
                    "Wajib"
                ) : (
                    <StatusBadge tone="neutral">Tidak digunakan</StatusBadge>
                ),
        },
        {
            header: "Institusi",
            align: "center",
            cell: (type) =>
                type.universities_count > 0 ? (
                    <Link
                        href={route("admin.universities.index", {
                            type: type.code,
                        })}
                        className="font-semibold text-tertiary hover:underline"
                    >
                        {type.universities_count.toLocaleString("id-ID")}
                    </Link>
                ) : (
                    0
                ),
        },
        {
            header: "Peserta",
            align: "center",
            cell: (type) => (
                <>
                    {type.interns_count.toLocaleString("id-ID")}
                    <ArchivedCount counts={type} />
                </>
            ),
        },
        {
            header: "Status",
            align: "center",
            cell: (type) =>
                type.is_active ? (
                    <StatusBadge tone="success">Aktif</StatusBadge>
                ) : (
                    <StatusBadge tone="neutral">Nonaktif</StatusBadge>
                ),
        },
        {
            header: "Aksi",
            align: "center",
            cell: (type) => (
                <RowActions>
                    <IconAction
                        icon="edit"
                        label={
                            type.is_system ? SYSTEM_EDIT : "Ubah jenis institusi"
                        }
                        title={type.is_system ? SYSTEM_EDIT : undefined}
                        tone="edit"
                        disabled={type.is_system}
                        onClick={() => openEdit(type)}
                    />
                    <IconAction
                        icon="delete"
                        label={
                            type.deletable
                                ? "Hapus jenis institusi"
                                : deleteHint(type)
                        }
                        title={type.deletable ? undefined : deleteHint(type)}
                        tone="delete"
                        disabled={!type.deletable}
                        onClick={() => openDelete(type)}
                    />
                </RowActions>
            ),
        },
    ];

    return (
        <AuthenticatedLayout
            header={
                <PageHeader title="Jenis Institusi">
                    <Link
                        href={route("admin.universities.index")}
                        className="text-sm font-semibold text-primary hover:underline"
                    >
                        Kembali
                    </Link>
                    <ActionButton label="Tambah" onClick={openCreate} />
                </PageHeader>
            }
        >
            <Head title="Jenis Institusi" />

            <TableCard>
                <DataTable
                    columns={columns}
                    rows={institutionTypes}
                    getRowKey={(type) => type.id}
                    emptyIcon="category"
                    emptyText="Belum ada jenis institusi."
                />

                <ClientTableFooter
                    from={institutionTypes.length > 0 ? 1 : 0}
                    to={institutionTypes.length}
                    total={institutionTypes.length}
                    page={1}
                    totalPages={1}
                    onPageChange={() => undefined}
                />
            </TableCard>

            <InstitutionTypeFormDialog
                institutionType={editing ?? undefined}
                open={formOpen}
                onOpenChange={setFormOpen}
            />

            <ConfirmDeleteDialog
                open={deleteOpen}
                onOpenChange={setDeleteOpen}
                title="Hapus jenis institusi ini?"
                description={
                    <>
                        Jenis institusi{" "}
                        <span className="font-semibold text-foreground">
                            {deleting?.name}
                        </span>{" "}
                        akan dihapus permanen.
                    </>
                }
                deleteUrl={
                    deleting
                        ? route("admin.universities.types.destroy", deleting.id)
                        : null
                }
            />
        </AuthenticatedLayout>
    );
}

const profileLabels = {
  admin: 'Administrador',
  patient: 'Paciente',
  secretaria: 'Secretaria',
};

export default function SignedInProfile({ user, role = user.role }) {
  const label = Object.hasOwn(profileLabels, role) ? profileLabels[role] : 'Outro';

  return (
    <div className="signed-in-profile" role="group" aria-label="Perfil conectado">
      <strong>{user.name}</strong>
      <span className="signed-in-profile__email">{user.email}</span>
      <span className="signed-in-profile__role">Perfil: {label}</span>
    </div>
  );
}

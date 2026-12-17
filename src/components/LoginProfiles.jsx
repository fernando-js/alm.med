const profiles = [
  ['patient', 'Paciente', '/entrar'],
  ['secretaria', 'Secretaria', '/admin?perfil=secretaria'],
  ['admin', 'Administrador', '/admin?perfil=admin'],
];

export default function LoginProfiles({ selected }) {
  return (
    <nav className="login-profiles" aria-label="Tipo de acesso">
      {profiles.map(([role, label, href]) => (
        <a key={role} href={href} aria-current={role === selected ? 'page' : undefined}>{label}</a>
      ))}
    </nav>
  );
}

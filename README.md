# ALM Anestesia

Site institucional em React/Vite com API PHP/MySQL preparada para hospedagem compartilhada.

## Desenvolvimento

```bash
npm install
npm run dev
```

Por padrão, o front busca posts publicados em `/api/posts` e usa conteúdos estáticos como fallback quando a API ainda não está configurada. Para apontar para outro backend em desenvolvimento, defina:

```bash
VITE_API_BASE_URL=https://exemplo.com/api npm run dev
```

## Publicação na Hostinger

Para usar o Git Deploy da Hostinger sem acessar o servidor, publique uma branch pronta para produção.

```bash
npm install
npm run deploy:hostinger
```

Esse comando cria/atualiza a branch local `hostinger-deploy` com somente:

- `index.html`
- `assets/`
- `favicon.svg`
- `.htaccess`
- `api/`

Depois envie a branch:

```bash
git push origin hostinger-deploy
```

No hPanel da Hostinger, configure o Git Deploy usando:

- Branch: `hostinger-deploy`
- Root directory / caminho de instalação: `public_html`

Assim a Hostinger publica exatamente o conteúdo final na raiz do site, sem criar `public_html/public_html` e sem expor os arquivos de desenvolvimento do projeto.

Configuração inicial:

1. Crie um banco MySQL e importe `api/database/schema.sql`.
2. No servidor, crie uma pasta `alm-config` no mesmo nível de `public_html`.
3. Copie `public_html/api/config/config.example.php` para `alm-config/config.php` e informe senha do banco, chave OpenAI e demais configurações nesse arquivo externo. O backend procura primeiro por esse arquivo persistente fora do `public_html`.
4. Se a hospedagem não permitir criar `alm-config`, use o fallback `public_html/api/config/config.php`.
5. A conferência de medicamentos em `/medicamentos` consulta primeiro a tabela local `medication_guidance_rules`, sem chamar IA. Depois consulta `medication_guidance_cache`, que guarda resultados anteriores por medicamento + contexto clínico normalizado. A OpenAI só é usada como fallback para medicamentos sem regra e sem cache. A ferramenta exige uma sessão da equipe. Preencha `app.medication_access_code` para exigir também um código.
6. Para criar o primeiro acesso médico/secretária, preencha `app.admin_setup_code` com um código forte, acesse `/admin`, clique em `Primeiro admin` e cadastre nome, e-mail e senha. Depois do primeiro admin, novos cadastros por setup ficam bloqueados; se quiser, deixe `admin_setup_code` vazio no servidor.
7. O paciente cria sua conta em `/paciente`, confirma o e-mail e define a senha. Após entrar, pode preencher a APA em `/pre-avaliacao`, acompanhar o status e enviar exames. Avaliações anteriores ao portal continuam disponíveis para a equipe e pelos links temporários já existentes.
8. O painel `/admin` exige login e mostra pacientes, avaliações, minutas geradas pela OpenAI e usuários da equipe e arquivos anexados à APA. Apenas perfil `admin` cria novos usuários; perfil `secretaria` revisa a lista de avaliações.
9. Para avisos por WhatsApp via UAZAPI, configure `whatsapp.enabled`, `whatsapp.base_url`, `whatsapp.token` e `whatsapp.team_numbers` no `alm-config/config.php`. As mensagens automáticas não incluem CPF, medicamentos, endereço ou laudo.
10. Quando a equipe clicar em `Revisado e avisar`, o sistema marca a avaliação como revisada e envia ao paciente um link temporário de status em `/paciente/acesso`, sem exibir dados clínicos.
11. A tabela inicial de medicamentos é semeada por `api/data/medication_guidance_rules.php` e atualizada automaticamente no banco quando o endpoint é usado. Resultados gerados por IA ou já avaliados também ficam em `medication_guidance_cache` para evitar nova chamada em pesquisa semelhante. Revise e adapte essa base ao protocolo institucional antes de usar como orientação operacional.
12. A conferência de medicamentos e a minuta de APA são apoio à triagem: não substituem avaliação médica, protocolo institucional ou orientação individualizada do anestesiologista/cirurgião/médico prescritor.
13. Não versionar nem compartilhar `config.php`.

## Documentos da pré-avaliação

A página `/pre-avaliacao`, acessada com a conta do paciente, aceita o envio opcional de laudo do cardiologista, exames de laboratório (múltiplos arquivos) e comprovante do Pix da consulta pré-anestésica online (R$ 160, Pix para o CNPJ 29.168.494/0001-08, da ALM Anestesia LTDA). Formatos aceitos: PDF, JPG, PNG e WEBP, com limite padrão de 10 MB por arquivo, 30 MB no total e 12 arquivos por envio. Os limites podem ser ajustados em `uploads.max_file_bytes`, `uploads.max_total_bytes` e `uploads.max_files` no `alm-config/config.php`. Confira também `upload_max_filesize` (pelo menos `10M`) e `post_max_size` (pelo menos `32M`) do PHP na Hostinger.

Os arquivos **não** ficam em `public_html` e não têm URL pública. Por padrão são salvos em `alm-uploads/pre-assessments/<id-da-avaliação>/`, ao lado de `public_html` e `alm-config`, com nome aleatório e permissões restritas (pastas `0700`, arquivos `0600`, quando o servidor permite). Para usar outro local, informe um caminho absoluto fora de `public_html` em `uploads.dir`; caminhos dentro da pasta pública são recusados. O download é feito somente pelo painel `/admin`, com login de admin ou secretaria, pelo endpoint autenticado da API.

A tabela `pre_anesthetic_documents` é criada automaticamente pela API quando necessária (e também está em `api/database/schema.sql` para instalações novas), sem apagar dados existentes. Antes de publicar, garanta que o usuário do PHP consiga criar e escrever em `alm-uploads` ao lado de `public_html`; se a hospedagem não permitir, crie a pasta manualmente com permissão de escrita apenas para o usuário do site. Faça backup dessa pasta junto com o banco de dados, pois os metadados ficam no MySQL e os arquivos ficam no disco.

## Área do paciente

- O backend cria as tabelas do portal no banco MySQL existente durante o primeiro uso. Cadastro, confirmação e recuperação de senha usam a função `mail()` do PHP. O endereço padrão é `contato@alm.med.br`. Para alterá-lo, use `app.patient_mail_from_email` na configuração da Hostinger.
- Os arquivos ficam no diretório `alm-patient-files`, no mesmo nível de `public_html`. Defina `app.patient_file_directory` se a Hostinger exigir outro caminho absoluto fora da raiz pública. O PHP precisa conseguir gravar no diretório. Configure `upload_max_filesize` para pelo menos `10M` e `post_max_size` para pelo menos `12M`.
- A consulta do paciente em `/paciente/medicamentos` usa a configuração existente da OpenAI para selecionar perguntas a levar à equipe. A conferência clínica em `/medicamentos` exige login da equipe.

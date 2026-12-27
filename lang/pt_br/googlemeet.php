<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Plugin strings are defined here.
 *
 * @package     mod_googlemeet
 * @category    string
 * @copyright   2020 Rone Santos <ronefel@hotmail.com>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['addcancelleddate'] = 'Adicionar data cancelada';
$string['addholidayperiod'] = 'Adicionar período de exclusão';
$string['addtocalendar'] = 'Adicionar ao meu calendário:';
$string['addtocalendar_google'] = 'Google Agenda (próxima aula)';
$string['addtocalendar_ics'] = 'Baixar .ics (todas as próximas aulas)';
$string['adminstatus'] = 'Status da sincronização do Google Meet';
$string['adminstatus_autosync'] = 'Sincronização automática com falhas ou desistências (últimos {$a} dias)';
$string['adminstatus_autosynchours'] = 'Sincronização automática (horas após a aula)';
$string['adminstatus_calendar'] = 'Alterações no Google Agenda e no Google Meet que falharam (últimos {$a} dias)';
$string['adminstatus_col_activity'] = 'Atividade';
$string['adminstatus_col_creator'] = 'Organizador da sala';
$string['adminstatus_col_lastsync'] = 'Última sincronização';
$string['adminstatus_deleted'] = 'Atividade excluída';
$string['adminstatus_exhausted'] = 'Aulas abandonadas';
$string['adminstatus_failedruns'] = 'Execuções com falha';
$string['adminstatus_intro'] = 'Trabalho em segundo plano com o Google de todas as atividades do Google Meet: sincronização automática de gravações, análises de IA e atualizações do Google Agenda. As falhas são mantidas por {$a} dias.';
$string['adminstatus_kind_caldelete'] = 'Excluir evento';
$string['adminstatus_kind_calupdate'] = 'Atualizar evento';
$string['adminstatus_lastauto'] = 'Última sincronização automática';
$string['adminstatus_lastfailure'] = 'Última falha';
$string['adminstatus_lastmanual'] = 'Última sincronização manual';
$string['adminstatus_lastsyncs'] = 'Última sincronização por atividade (mais antigas primeiro)';
$string['adminstatus_link'] = 'Abrir a página de status da sincronização (falhas da sincronização automática, análises de IA travadas, última sincronização por atividade)';
$string['adminstatus_none'] = 'Nada a relatar.';
$string['adminstatus_operation'] = 'Operação';
$string['adminstatus_recording'] = 'Gravação';
$string['adminstatus_retries'] = 'Novas tentativas';
$string['adminstatus_retrying'] = 'Aulas aguardando uma nova tentativa';
$string['adminstatus_since'] = 'Desde';
$string['adminstatus_status_error'] = 'Erro';
$string['adminstatus_status_exhausted'] = 'Abandonada';
$string['adminstatus_status_queued'] = 'Na fila';
$string['adminstatus_status_retry'] = 'Nada ainda, haverá nova tentativa';
$string['adminstatus_status_running'] = 'Em execução';
$string['adminstatus_status_success'] = 'OK';
$string['adminstatus_stuckai'] = 'Análises de IA que parecem travadas';
$string['adminstatus_truncated'] = 'Apenas as primeiras {$a} atividades são listadas.';
$string['ai_analysis'] = 'Análise de IA';
$string['ai_analysis_available'] = 'Análise de IA disponível';
$string['ai_analysis_changed'] = 'A análise desta gravação mudou depois que você a abriu. Feche este formulário e abra-o de novo para ver a versão atual.';
$string['ai_analyze_empty_transcript'] = 'Por favor, cole uma transcrição primeiro';
$string['ai_analyze_replace_confirm'] = 'Isso substituirá o resumo, os pontos-chave e os tópicos atuais pelos gerados pelo Gemini a partir da transcrição, e eles serão salvos imediatamente. Os capítulos não são alterados.';
$string['ai_analyze_success'] = 'Análise concluída! Revise e salve os resultados.';
$string['ai_analyze_transcript_hint'] = 'Cole a transcrição do Google Meet e clique em "Analisar com Gemini" para gerar automaticamente o resumo, pontos-chave e tópicos.';
$string['ai_analyze_with_gemini'] = 'Analisar com Gemini';
$string['ai_analyzing'] = 'Analisando…';
$string['ai_autogenerate'] = 'Gerar análise automaticamente';
$string['ai_autogenerate_desc'] = 'Analisa cada nova gravação assim que ela é sincronizada, sem esperar que um professor peça. Exige uma transcrição e nunca envia o vídeo.

* **Ligada**: quando o site quer um resumo para todas as aulas e os limites da chave do Gemini permitem.
* **Desligada**: quando cada professor decide quais gravações vale a pena analisar.

Com "Revisar o conteúdo de IA e as anotações do Gemini antes que os alunos os vejam" ligada, os alunos ainda esperam que um professor o publique.';
$string['ai_badge_label'] = 'Análise de IA';
$string['ai_busy'] = 'A análise desta gravação está sendo salva por outra solicitação. Tente de novo em alguns segundos.';
$string['ai_check_status'] = 'Verificar status';
$string['ai_copied'] = 'Copiado!';
$string['ai_copy_transcript'] = 'Copiar';
$string['ai_edit_cancel'] = 'Cancelar';
$string['ai_edit_keypoints_placeholder'] = 'Digite os pontos-chave (um por linha)…';
$string['ai_edit_manual'] = 'Editar análise';
$string['ai_edit_manual_title'] = 'Editar análise de IA';
$string['ai_edit_save'] = 'Salvar';
$string['ai_edit_saved'] = 'Análise salva com sucesso';
$string['ai_edit_saving'] = 'Salvando…';
$string['ai_edit_summary_placeholder'] = 'Digite um resumo da aula…';
$string['ai_edit_topics_placeholder'] = 'Digite os tópicos (separados por vírgula ou por linha)…';
$string['ai_edit_transcript_placeholder'] = 'Cole a transcrição aqui…';
$string['ai_error'] = 'Erro ao gerar a análise: {$a}';
$string['ai_error_generic'] = 'Erro ao gerar a análise. Tente novamente mais tarde ou fale com o administrador.';
$string['ai_error_safety'] = 'O Gemini bloqueou esta análise com seus filtros de segurança de conteúdo (considerou o conteúdo sensível). Verifique a transcrição, ou reduza o limite de segurança nas configurações do plugin, e gere a análise novamente.';
$string['ai_error_stuck'] = 'A análise ficou "em andamento" por mais de {$a} minutos e foi interrompida. Ela será tentada novamente de forma automática; você também pode gerá-la de novo.';
$string['ai_error_unknown'] = 'Ocorreu um erro desconhecido. Tente novamente.';
$string['ai_generate'] = 'Gerar análise de IA';
$string['ai_generated_on'] = 'Gerada em';
$string['ai_generating'] = 'Gerando análise…';
$string['ai_invalid_analysis'] = 'A IA retornou uma análise que não pôde ser processada: {$a}';
$string['ai_keypoints'] = 'Pontos-chave';
$string['ai_keypoints_count'] = '{$a} ponto-chave';
$string['ai_keypoints_count_plural'] = '{$a} pontos-chave';
$string['ai_model'] = 'Modelo';
$string['ai_noanalysis'] = 'Nenhuma análise de IA disponível ainda.';
$string['ai_noanalysis_hint'] = 'Clique no botão acima para gerar um resumo, pontos-chave e transcrição com IA.';
$string['ai_not_configured'] = 'Os recursos de IA não estão configurados. Entre em contato com o administrador.';
$string['ai_notconfigured'] = 'A análise de IA não está habilitada neste site.';
$string['ai_process_task'] = 'Processar análises de IA pendentes';
$string['ai_process_video_task'] = 'Processar análise de IA do vídeo';
$string['ai_processing_background'] = 'Análise em andamento';
$string['ai_processing_background_hint'] = 'A transcrição da gravação está sendo obtida e analisada (o vídeo em si não é baixado). Isso pode levar alguns minutos. A página será atualizada automaticamente ao terminar.';
$string['ai_queued_since'] = 'Na fila desde {$a}';
$string['ai_regenerate'] = 'Gerar novamente';
$string['ai_regenerate_replace_confirm'] = 'Isso substituirá o resumo, os pontos-chave, os tópicos e os capítulos atuais por uma nova análise da gravação.';
$string['ai_replace_confirm_button'] = 'Substituir';
$string['ai_replace_confirm_title'] = 'Substituir a análise atual?';
$string['ai_replace_manual_warning'] = 'Esta análise foi editada manualmente: essas alterações serão perdidas.';
$string['ai_save_empty'] = 'Nada foi salvo: preencha pelo menos um campo.';
$string['ai_settings'] = 'Recursos de IA (Gemini)';
$string['ai_settings_desc'] = 'Resumos, pontos-chave, tópicos, capítulos e questões de prática feitos pelo Google Gemini a partir da transcrição de cada gravação. Nada é enviado ao Gemini enquanto "Habilitar recursos de IA" não estiver ligada e não houver uma chave.';
$string['ai_status_chip_failed_student'] = 'Análise indisponível';
$string['ai_status_chip_failed_teacher'] = 'Erro de análise';
$string['ai_status_chip_pending'] = 'Análise na fila';
$string['ai_status_chip_processing'] = 'Análise em andamento';
$string['ai_status_chip_stuck'] = 'Análise travada';
$string['ai_status_pending'] = 'Pendente';
$string['ai_status_processing'] = 'Processando';
$string['ai_status_stuck'] = 'A análise parece travada: está "em andamento" há mais de {$a} minutos. Você pode tentar novamente.';
$string['ai_status_stuck_panel'] = 'A análise parece travada (está em andamento há tempo demais). Use "Gerar novamente" para tentar de novo.';
$string['ai_stuck_retry'] = 'Tentar a análise novamente';
$string['ai_subtitles_unavailable'] = 'Não foram encontradas legendas geradas automaticamente para esta gravação. Clique em "Transcrever a partir do vídeo" para baixar a gravação completa e gerar uma transcrição.';
$string['ai_summary'] = 'Resumo';
$string['ai_texts_erased'] = 'A transcrição e as anotações desta gravação foram apagadas em uma exclusão de dados, por isso a IA não pode analisá-la. Você ainda pode escrever a análise à mão.';
$string['ai_topics'] = 'Tópicos';
$string['ai_transcribe_from_video'] = 'Transcrever a partir do vídeo';
$string['ai_transcribe_from_video_confirm'] = 'Isto irá baixar o vídeo completo (pode ocupar vários GB). Deseja continuar?';
$string['ai_transcript'] = 'Transcrição';
$string['ai_transcript_loading'] = 'Carregando transcrição…';
$string['ai_transcript_unavailable'] = 'Nenhuma transcrição disponível para esta gravação.';
$string['ai_video_not_public'] = 'Não foi possível baixar o vídeo para a análise completa: o Google retornou uma página de erro em vez do vídeo. A gravação precisa estar compartilhada com qualquer pessoa que tenha o link, o que é controlado pela configuração do site "Compartilhar as gravações com qualquer pessoa que tenha o link", ou ter legendas automáticas.';
$string['aicontext'] = 'Contexto de ensino para a IA';
$string['aicontext_desc'] = 'Que tipo de aulas este site tem: a área, o público, a prova em preparação. Acompanha cada pedido ao Gemini, para que resumos, tópicos, capítulos e questões de prática usem o foco e os termos certos. Até 500 caracteres; vazio não envia contexto.

**Exemplo**: "Aulas ao vivo de preparação para exames de habilitação em enfermagem".';
$string['aimodel'] = 'Modelo de IA';
$string['aimodel_desc'] = 'O modelo do Gemini que analisa as gravações.

* **Gemini 3.5 Flash (Estável, padrão)**: um bom equilíbrio entre qualidade, velocidade e custo.
* **Gemini 3.1 Flash Lite (Estável, barato/rápido, alternativa)**: o mais barato e rápido; também é usado automaticamente quando o modelo escolhido não responde.
* **Gemini 3.1 Pro (Prévia, o mais capaz)**: a melhor análise, mais lenta e com limites menores. O Google pode mudar ou retirar um modelo em prévia.
* **Gemini 3 Flash (Prévia)**: rápido, em prévia.
* **Gemini 2.5 Flash (Rápido)**: a geração anterior, rápido.
* **Gemini 2.5 Pro (Mais capaz)**: a geração anterior, mais capaz e mais lento.

**Quando usar cada um**

* A maioria dos sites: Gemini 3.5 Flash.
* Muitas gravações por dia com orçamento pequeno: Gemini 3.1 Flash Lite.
* Aulas longas ou muito técnicas em que os resumos ficam aquém: Gemini 3.1 Pro.';
$string['aimodel_note_capable'] = 'Mais capaz';
$string['aimodel_note_default'] = 'Estável, padrão';
$string['aimodel_note_fallback'] = 'Estável, barato/rápido, alternativa';
$string['aimodel_note_fast'] = 'Rápido';
$string['aimodel_note_preview'] = 'Prévia';
$string['aimodel_note_previewcapable'] = 'Prévia, o mais capaz';
$string['aimodel_option'] = '{$a->name} ({$a->note})';
$string['aireview_bulk_hint'] = 'Abra cada aula para revisá-la ou publique todos os resumos de uma só vez, se já tiver conferido.';
$string['aireview_bulk_message'] = '{$a} resumos de IA aguardam a sua revisão: os alunos ainda não podem vê-los.';
$string['aireview_bulk_message_one'] = '1 resumo de IA aguarda a sua revisão: os alunos ainda não podem vê-lo.';
$string['aireview_chip'] = 'Revisão pendente';
$string['aireview_pending_hint'] = 'Confira o resumo, os pontos-chave, os tópicos e os capítulos (por exemplo, se não aparecem dados pessoais de alunos) e publique-os. Salvar uma edição manual também os publica.';
$string['aireview_pending_title'] = 'Revisão pendente — os alunos ainda não podem ver';
$string['aireview_publish'] = 'Publicar resumo';
$string['aireview_publish_all'] = 'Publicar todos os resumos revisáveis';
$string['aireview_publish_all_button'] = 'Publicar todos';
$string['aireview_publish_all_confirm'] = '{$a} resumos de IA ficarão visíveis para os alunos. Você os revisou?';
$string['aireview_publish_changed'] = 'Este resumo mudou depois que você abriu a página (uma nova execução da IA terminou). A página será recarregada para que você revise o novo texto antes de publicá-lo.';
$string['aireview_publish_failed'] = 'Não foi possível publicar o resumo. Recarregue a página e tente novamente.';
$string['aisafetythreshold'] = 'Limite de segurança do Gemini';
$string['aisafetythreshold_desc'] = 'A partir de que probabilidade de dano o Gemini se recusa a processar uma transcrição.

* **Bloquear apenas conteúdo nocivo de alta probabilidade (recomendado)**: recusa só os casos mais claros.
* **Bloquear probabilidade média e alta**: recusa mais, com alguns enganos.
* **Bloquear probabilidade baixa, média e alta (mais rígido)**: recusa diante de qualquer suspeita.
* **Não bloquear (sujeito à política do Google)**: recusa só o que o Google sempre bloqueia.

**Quando usar cada uma**

* Aulas de direito, saúde ou segurança, cujas palavras os níveis mais rígidos bloqueiam por engano: o valor recomendado, ou não bloquear se as análises ainda falharem.
* Aulas para crianças: média e alta.

Uma análise bloqueada aparece para o professor como um erro que explica o motivo.';
$string['aisafetythreshold_high'] = 'Bloquear apenas conteúdo nocivo de alta probabilidade (recomendado)';
$string['aisafetythreshold_low'] = 'Bloquear probabilidade baixa, média e alta (mais rígido)';
$string['aisafetythreshold_medium'] = 'Bloquear probabilidade média e alta';
$string['aisafetythreshold_none'] = 'Não bloquear (sujeito à política do Google)';
$string['aistuckminutes'] = 'Análise travada após (minutos)';
$string['aistuckminutes_desc'] = 'Quantos minutos uma análise de IA pode ficar "em andamento" antes de ser tratada como travada. No mínimo 45.

* Os professores a veem como travada, com um botão para tentar novamente.
* A tarefa agendada a marca como falha e tenta de novo.

**Exemplo**: com 60, uma análise interrompida às 10h por um reinício do servidor aparece como travada às 11h.';
$string['at'] = 'às';
$string['attachments'] = 'Arquivos para os alunos baixarem';
$string['attachments_help'] = 'Arquivos que pertencem à atividade inteira. Quem pode abrir a atividade os vê como uma lista para baixar na página dela; sem arquivos, a lista não aparece.

**Exemplo**: o plano do curso e o modelo de slides usado em todas as aulas. O material de uma única aula fica junto da gravação dela, em "Gerenciar materiais".';
$string['attachmentsheader'] = 'Anexos';
$string['attendance_activity'] = 'Ler a presença real do Google Meet';
$string['attendance_activity_disabled'] = 'A presença não está habilitada para esta atividade. <a href="{$a}">Habilite-a nas configurações da atividade</a>.';
$string['attendance_activity_help'] = 'Depois de cada aula, lê do Google Meet quem entrou, quando e por quanto tempo, e associa essas pessoas às inscritas no curso.

* As pessoas são associadas pela conta Google, quando ela é conhecida: a do organizador, uma já vinculada nesta atividade, uma que a pessoa conectou ou uma que alguém comprovou no login do site. Senão, pelo nome.
* Quem não é associado aparece à parte, e você pode vinculá-lo manualmente.
* Os professores aparecem em uma lista própria.

**Quando usar**

* A presença na aula ao vivo conta para o curso: ligue antes da primeira aula.
* Os alunos costumam assistir à gravação: deixe desligada e use o relatório de visualização.

Só funciona para reuniões organizadas pela conta indicada em "E-mail do organizador", e o Google guarda esses dados por cerca de 30 dias.';
$string['attendance_activity_relink'] = 'Se o organizador vinculou a conta Google antes de este site solicitar acesso aos dados de reuniões do Google Meet, ele precisa vinculá-la de novo. Um aviso na página da atividade informa quando.';
$string['attendance_all_sessions'] = 'Todas as aulas';
$string['attendance_busy'] = 'Outra pessoa está alterando a presença desta atividade. Tente novamente em alguns segundos.';
$string['attendance_col_clicked'] = 'Clicou para entrar';
$string['attendance_col_clicked_help'] = 'Quando a pessoa clicou pela primeira vez para entrar na aula pelo Moodle, segundo o registro do site.

* **Com horário em "Entrou"**: a pessoa entrou na reunião.
* **Sem horário em "Entrou"**: a pessoa tentou. Se a presença já foi lida, o Google Meet não tem registro dela na reunião: ela pode ter parado na prévia, ou entrado com uma conta ou um nome ainda não associado.
* **Vazio, com horário em "Entrou"**: a pessoa provavelmente entrou sem passar pelo Moodle, pelo Google Agenda ou pelo link da sala.

Um clique não é presença.';
$string['attendance_col_joined'] = 'Entrou';
$string['attendance_col_left'] = 'Saiu';
$string['attendance_col_matchedby'] = 'Associação';
$string['attendance_col_meetname'] = 'Nome no Meet';
$string['attendance_col_minutes'] = 'Minutos';
$string['attendance_col_minuteslate'] = 'Minutos de atraso';
$string['attendance_col_name'] = 'Nome';
$string['attendance_col_participanttype'] = 'Entrou como';
$string['attendance_col_role'] = 'Papel';
$string['attendance_col_sessions'] = 'Entradas';
$string['attendance_col_status'] = 'Situação';
$string['attendance_col_student'] = 'Aluno';
$string['attendance_download'] = 'Baixar presença';
$string['attendance_header'] = 'Presença';
$string['attendance_heading'] = 'Presença real (Google Meet)';
$string['attendance_heading_desc'] = 'Quem entrou em cada aula ao vivo, quando e por quanto tempo, lido da API REST do Google Meet depois que a aula termina. O Google só retorna as reuniões organizadas pela conta vinculada na atividade e costuma informar nomes e ids do Google, não endereços de e-mail: as pessoas são associadas pela conta Google, quando ela é conhecida, e senão pelo nome, e um professor vincula as demais manualmente.';
$string['attendance_intro'] = 'Quem entrou em cada aula ao vivo, lido do Google Meet depois que a aula termina. As durações somam todo o tempo em que cada pessoa esteve na sala.';
$string['attendance_kept'] = 'O Google não tem mais todas as reuniões desta aula. A presença lida antes foi mantida.';
$string['attendance_kind_absent'] = 'Não compareceu';
$string['attendance_kind_present'] = 'Compareceu';
$string['attendance_kind_unmatched'] = 'Não associado';
$string['attendance_link'] = 'Vincular';
$string['attendance_link_changed'] = 'Outra pessoa alterou a associação deste participante enquanto isso. Confira e tente de novo.';
$string['attendance_link_choose'] = 'Escolha um aluno…';
$string['attendance_link_duplicate'] = 'Esse aluno já aparece nesta aula.';
$string['attendance_link_label'] = 'Aluno para o participante {$a}';
$string['attendance_link_taken'] = 'Esta conta Google já está vinculada a {$a->student} na aula de {$a->session}. Desfaça esse vínculo lá primeiro.';
$string['attendance_link_taken_other'] = 'Esta conta Google já está vinculada a outro aluno desta atividade.';
$string['attendance_linked'] = 'Participante vinculado. A mesma conta Google será associada automaticamente nas próximas aulas.';
$string['attendance_login_needed'] = 'Faça login com a conta Google que organiza as reuniões para ler a presença delas.';
$string['attendance_matched'] = 'Participantes já associados';
$string['attendance_matched_intro'] = 'Uma associação por nome pode estar errada quando duas pessoas têm nomes parecidos. Mova o participante para o aluno que realmente entrou ou desfaça o pareamento para deixá-lo sem associação.';
$string['attendance_matchedby_account'] = 'por conta Google';
$string['attendance_matchedby_email'] = 'por e-mail';
$string['attendance_matchedby_googleuser'] = 'vinculado em outra aula';
$string['attendance_matchedby_manual'] = 'vinculado manualmente';
$string['attendance_matchedby_name'] = 'por nome';
$string['attendance_matchedby_organiser'] = 'pela conta Google do organizador';
$string['attendance_matchedby_unlinked'] = 'desvinculado por um professor';
$string['attendance_move'] = 'Mover para outro aluno';
$string['attendance_move_choose'] = 'Escolha o aluno que este participante realmente é.';
$string['attendance_move_effect'] = 'Um participante conectado ao Google passa a ser associado ao aluno escolhido também nas próximas aulas. Um participante anônimo é movido só nesta aula, e nas próximas esse nome fica para você parear.';
$string['attendance_move_intro'] = '"{$a->participant}" está associado a {$a->student}. Escolha o aluno que realmente entrou com esse nome.';
$string['attendance_move_submit'] = 'Mover';
$string['attendance_move_title'] = 'Mover "{$a}" para outro aluno';
$string['attendance_moved'] = 'Participante movido para o aluno escolhido.';
$string['attendance_organiser'] = 'Organizador';
$string['attendance_pair'] = 'Parear participantes';
$string['attendance_pair_absent'] = 'Alunos que não compareceram';
$string['attendance_pair_back'] = 'Voltar para a aula';
$string['attendance_pair_choose'] = 'Escolha um aluno e um participante para parear.';
$string['attendance_pair_intro'] = 'Escolha um aluno que não compareceu e o participante do Meet que é esse aluno e pareie os dois. Um participante conectado ao Google passa a ser associado a esse aluno também nas próximas aulas; um participante anônimo ou por telefone é pareado só nesta aula.';
$string['attendance_pair_noabsent'] = 'Todos os alunos compareceram a esta aula.';
$string['attendance_pair_nounmatched'] = 'Todos os participantes estão associados a um usuário.';
$string['attendance_pair_others'] = 'Outros alunos do curso';
$string['attendance_pair_submit'] = 'Parear';
$string['attendance_pair_unmatched'] = 'Participantes não associados';
$string['attendance_refetch'] = 'Ler a presença novamente';
$string['attendance_refetch_queued'] = 'A presença será lida novamente nos próximos minutos.';
$string['attendance_relink_account'] = 'A presença é lida com a conta Google que organiza as reuniões, {$a->email}, e não é essa a conta vinculada agora. <a href="{$a->url}">Desvincule a conta Google</a> e entre com {$a->email}.';
$string['attendance_relink_done'] = 'A conta Google foi desvinculada. Faça login novamente para conceder acesso à presença do Meet.';
$string['attendance_relink_notice'] = 'Para ler a presença real, vincule sua conta Google novamente para que o Google conceda acesso aos dados de presença do Meet: <a href="{$a}">desvincule a conta Google</a> e depois faça login novamente.';
$string['attendance_relink_organiser'] = 'A presença não pode ser lida até que o organizador da sala ({$a}) vincule sua conta Google novamente a partir desta atividade.';
$string['attendance_session_heading'] = 'Aula de {$a}';
$string['attendance_site_disabled'] = 'A presença real está desabilitada neste site.';
$string['attendance_staff'] = 'Equipe';
$string['attendance_status_done'] = 'Lida';
$string['attendance_status_error'] = 'Erro ao ler a presença';
$string['attendance_status_nodata'] = 'O Google não retornou nenhuma reunião para esta aula';
$string['attendance_status_none'] = 'Não lida';
$string['attendance_status_pending'] = 'Aguardando leitura';
$string['attendance_status_scope'] = 'O organizador deve vincular o Google novamente';
$string['attendance_students'] = 'Alunos';
$string['attendance_title'] = 'Presença';
$string['attendance_type_anonymous'] = 'Anônimo';
$string['attendance_type_phone'] = 'Telefone';
$string['attendance_type_signedin'] = 'Conectado ao Google';
$string['attendance_unlink'] = 'Desvincular';
$string['attendance_unlink_title'] = 'Desfazer a associação de "{$a}" com este aluno';
$string['attendance_unlinked'] = 'O participante não está mais associado a um aluno e continuará sem associação nas próximas leituras.';
$string['attendance_unpair'] = 'Desfazer pareamento';
$string['attendanceenabled'] = 'Habilitar presença real';
$string['attendanceenabled_desc'] = 'Acrescenta às configurações de cada atividade a opção de ler a presença. Nenhuma presença é lida até que um professor a ligue ali.

* Exige a permissão meetings.space.readonly, a mesma usada pelo registro da reunião no Google Meet em "Onde procurar as gravações". O Google a classifica como sensível e pode pedir a verificação do seu cliente OAuth.
* Os professores que vincularam a conta antes de essa permissão ser solicitada são convidados a vincular de novo.
* A partir daí, o plugin guarda a conta Google (o id e o endereço) de quem entra no Moodle com o Google, para que a presença reconheça a pessoa. Cada um vê e remove as suas no próprio perfil.

Guarda os nomes das pessoas na reunião, inclusive as de fora do curso, e cada entrada e saída delas: avise os participantes antes de ligar.';
$string['attendancepassdays'] = 'Dias em que cada entrada e saída é mantida';
$string['attendancepassdays_desc'] = 'Por quantos dias, depois de ler a presença de uma aula, o site mantém cada momento em que uma pessoa entrou e saiu da reunião.

* **0**: sempre mantidos.
* **1 ou mais**: depois desse prazo são excluídos. A primeira entrada, a última saída e o tempo total continuam na presença.

**Exemplo**: com 180, as entradas e saídas de uma aula lida em 1º de março são excluídas no fim de agosto.

Elas mostram quando cada pessoa esteve fora durante uma aula. O Google guarda uma reunião por apenas 30 dias: depois disso, o que foi excluído aqui não pode ser lido de novo.';
$string['autosync_authalert_action_api'] = 'Ative a Google Calendar API, a Google Drive API e a Google Meet API no console do Google Cloud';
$string['autosync_authalert_action_token'] = 'Vincule a conta Google novamente a partir de uma atividade do Google Meet';
$string['autosync_authalert_body'] = 'A sincronização automática do Google Meet está bloqueada.

Motivo: {$a->reason}
Conta afetada: {$a->account}
Ação necessária: {$a->action}';
$string['autosync_authalert_subject'] = '[googlemeet] Sincronização automática bloqueada: {$a->reason}';
$string['autosyncfailed_body'] = 'A sincronização automática não encontrou uma gravação no Google Drive para a aula de {$a->date} em "{$a->name}" ({$a->course}) após {$a->attempts} tentativas e parou de tentar.

Verifique se a aula foi gravada e se a gravação está no Google Drive do organizador; depois, sincronize as gravações manualmente a partir da atividade. Se a sincronização não a encontrar, o organizador pode vinculá-la manualmente por lá:
{$a->url}';
$string['autosyncfailed_subject'] = 'Nenhuma gravação encontrada para "{$a->name}" ({$a->date})';
$string['autosynchours'] = 'Horas após o fim da aula para sincronizar';
$string['autosynchours_default'] = 'Horas para sincronizar em novas atividades';
$string['autosynchours_default_desc'] = 'Valor inicial das novas atividades em "Horas após o fim da aula para sincronizar": quantas horas depois do fim de uma aula o Moodle procura a gravação pela primeira vez. As atividades existentes mantêm o que têm.

* **0**: as novas atividades ficam sem sincronização automática até que um professor a ligue.
* **1 ou mais**: a espera até a primeira tentativa.

**Exemplo**: com 4, uma aula que termina às 20h é procurada à meia-noite.';
$string['autosynchours_help'] = 'Quantas horas depois do fim de uma aula o Moodle procura a gravação pela primeira vez.

* **0**: sem sincronização automática. As gravações só chegam quando o organizador usa "Sincronizar com o Google Drive".
* **1 ou mais**: a espera até a primeira tentativa. Enquanto não houver gravação, o Moodle tenta de novo, com a quantidade e o intervalo definidos no site; depois para e avisa os professores uma única vez.

**Quando usar cada uma**

* O Google costuma liberar a gravação logo depois da aula e os alunos estão esperando por ela: 1 ou 2.
* Aulas longas, que o Google demora mais para processar: 4 ou mais.
* A atividade não é gravada: 0, para que ninguém seja avisado da falta de uma gravação.

**Exemplo**: uma aula termina às 20h com 4 aqui, e o site permite 3 tentativas com 3 horas de intervalo. O Moodle procura à meia-noite, às 3h e às 6h.';
$string['autosyncproblem_body'] = 'A sincronização automática não pôde procurar a gravação da aula de {$a->date} em "{$a->name}" ({$a->course}).

{$a->problem}

Depois de resolver, sincronize as gravações na página da atividade:
{$a->url}';
$string['autosyncproblem_subject'] = 'As gravações de "{$a->name}" não estão sendo sincronizadas';
$string['cachedef_userinfo'] = 'Informações da conta Google vinculada (por sessão)';
$string['calendar_action_enterroom'] = 'Ir para a sala de aula';
$string['calendar_ics_activity'] = 'Página da atividade: {$a}';
$string['calendar_ics_join'] = 'Entrar na aula: {$a}';
$string['calendar_ics_name'] = '{$a->name} ({$a->course})';
$string['calendareventname'] = 'Aula ao vivo: {$a}';
$string['calsync_failed_body_delete'] = 'A atividade "{$a->name}" foi excluída no Moodle, mas seu evento do Google Agenda não pôde ser excluído: {$a->reason}

Exclua o evento manualmente no Google Agenda se ele não for mais necessário.';
$string['calsync_failed_body_update'] = 'As alterações em "{$a->name}" foram salvas no Moodle, mas seu evento do Google Agenda não pôde ser atualizado: {$a->reason}

Verifique o evento no Google Agenda (nome, data, horários e repetição) ou salve a atividade novamente depois de resolver o problema.';
$string['calsync_failed_subject_delete'] = 'Evento do Google Agenda de "{$a->name}" não excluído';
$string['calsync_failed_subject_update'] = 'Evento do Google Agenda de "{$a->name}" não atualizado';
$string['calsync_reason_nocreator'] = 'nenhum usuário ativo do Moodle é o único dono da conta Google que criou a sala ({$a}), ou o organizador registrado foi excluído ou suspenso.';
$string['calsync_reason_notlinked'] = 'a conta que criou a sala ({$a}) não está vinculada ao Google no Moodle, ou seu acesso expirou.';
$string['calsync_reason_shared'] = 'outra atividade (uma cópia) usa o mesmo evento do Google; ele foi mantido sem alterações.';
$string['cancelleddate'] = 'Data';
$string['cancelleddates'] = 'Aulas canceladas';
$string['cancelleddates_help'] = 'Dias em que uma aula agendada não vai acontecer. A aula continua no cronograma, marcada como "Cancelada", com o motivo, se houver, e fica sem lembrete e sem sincronização de gravação.

**Exemplo**: o professor está doente em 12 de maio: adicione essa data com o motivo "doença do professor". Para um período inteiro sem aulas, use "Períodos de exclusão".';
$string['cancelledreason'] = 'Motivo (opcional)';
$string['cancelledreason_placeholder'] = 'por exemplo, doença do professor';
$string['chapter_copy_link'] = 'Copiar link para este momento';
$string['chapter_copy_link_aria'] = 'Copiar link para {$a}';
$string['chapter_jump_aria'] = '{$a->title}, começa em {$a->timestamp}';
$string['chapter_link_copied'] = 'Link para {$a} copiado';
$string['chapter_link_copy_manual'] = 'Copie este link: {$a}';
$string['chapter_no_transcript_error'] = 'Não há transcrição disponível para gerar capítulos.';
$string['chapter_seek_announce'] = 'Vídeo movido para {$a}';
$string['chapter_timestamp_copied'] = 'Marcação de tempo copiada: {$a}';
$string['chapter_timestamp_reference'] = 'Marcação de tempo: {$a}';
$string['chapter_transcript_highlighted'] = 'Transcrição movida para {$a}';
$string['chapters_hide'] = 'Ocultar';
$string['chapters_show'] = 'Mostrar';
$string['chapters_student_hint'] = 'O vídeo não pode ser reproduzido aqui; use as marcações de tempo como referência enquanto o assiste no Drive.';
$string['chapters_teacher_hint'] = 'O vídeo não pode ser reproduzido aqui; selecione um capítulo para destacar sua marcação de tempo na transcrição.';
$string['checkweekdays'] = 'Selecione os dias da semana que se enquadram no intervalo de datas selecionado.';
$string['classroom_kicker'] = 'Aula ao vivo';
$string['classroom_lessons'] = 'Aulas gravadas';
$string['completiondetail:practice'] = 'Responder a {$a} questões de prática';
$string['completiondetail:recordings'] = 'Assistir a {$a} aulas';
$string['completiondetail:watchpercent'] = 'Assistir a {$a}% das aulas';
$string['completionpractice'] = 'Responder a pelo menos esta quantidade de questões de prática';
$string['completionpractice_help'] = 'A atividade é concluída quando o aluno responde a pelo menos esta quantidade de questões de prática diferentes das aulas. Contam as respostas certas e as erradas, e responder de novo à mesma questão não conta.

**Exemplo**: com 10, um aluno que responde a seis questões de uma aula e quatro de outra conclui a atividade.

Exige questões de prática publicadas: com menos do que esta quantidade, ninguém consegue concluir a atividade.';
$string['completionrecordings'] = 'Assistir a pelo menos esta quantidade de aulas';
$string['completionrecordings_help'] = 'A atividade é concluída quando o aluno assiste a pelo menos esta quantidade de aulas gravadas.

Uma aula conta como assistida depois que a página dela fica aberta e visível por 8 minutos, ou por 60% da gravação quando isso for menos. "Marcar como assistida" não conta aqui, nem as gravações ocultas, as que estão na lixeira ou os "Outros vídeos desta reunião".

**Exemplo**: com 5, um aluno que assistiu a cinco aulas quaisquer conclui a atividade, mesmo que outras sejam gravadas depois.';
$string['completionrule_range'] = 'Digite um número inteiro entre 1 e {$a}.';
$string['completionwatchpercent'] = 'Assistir a pelo menos esta porcentagem das aulas visíveis';
$string['completionwatchpercent_help'] = 'A atividade é concluída quando o aluno assiste a pelo menos esta porcentagem das aulas gravadas que os alunos podem ver.

Uma aula conta como assistida depois que a página dela fica aberta e visível por 8 minutos, ou por 60% da gravação quando isso for menos. "Marcar como assistida" não conta aqui, nem as gravações ocultas, as que estão na lixeira ou os "Outros vídeos desta reunião".

**Exemplo**: com 80 e dez aulas, o aluno precisa assistir a oito. Quando a décima primeira é gravada, a porcentagem é recalculada na próxima vez que o aluno avançar.';
$string['continue_latest_cta'] = 'Ver aula';
$string['continue_latest_label'] = 'Última aula';
$string['continue_watching_cta'] = 'Continuar assistindo';
$string['continue_watching_empty'] = 'Sua próxima aula pendente aparecerá aqui quando as aulas forem gravadas.';
$string['continue_watching_empty_title'] = 'Nenhuma aula pendente';
$string['continue_watching_label'] = 'Continuar assistindo';
$string['creatoremail'] = 'E-mail do organizador';
$string['creatoremail_changedenied'] = 'Somente um administrador do site, ou o dono dessa conta Google enquanto estiver conectado a ela, pode alterar o e-mail do organizador.';
$string['creatoremail_error'] = 'Digite um e-mail válido';
$string['creatoremail_help'] = 'A conta Google dona da sala. O Moodle lê as gravações do Google Drive dela, e ela é a única que pode usar "Sincronizar com o Google Drive".

* Você pode informar a sua própria conta Google conectada ou o seu e-mail do Moodle.
* Somente um administrador do site pode indicar outra pessoa.

**Exemplo**: outro professor assume as aulas. Ele conecta a própria conta Google, abre estas configurações e informa o endereço dela aqui; a partir daí, a sincronização procura no Google Drive dele.

A sincronização automática e a presença param de funcionar se essa pessoa sair do site ou desconectar o Google.';
$string['creatoremail_notyours'] = 'O e-mail do organizador deve ser da sua própria conta Google ou o seu e-mail do Moodle. Só um administrador do site pode indicar outro usuário.';
$string['date'] = 'Data';
$string['drivesource_changedenied'] = 'Só o organizador ou um administrador do site pode mudar isto: este campo define o que é procurado no Google Drive do organizador.';
$string['duration'] = 'Duração';
$string['earlierto'] = 'A data da aula não pode ser anterior à data de início do curso ({$a}).';
$string['emailcontent'] = 'Texto do lembrete';
$string['emailcontent_default'] = '<p>Olá, %userfirstname%,</p>
<p>Você tem uma aula ao vivo no Google Meet em %coursename%:</p>
<p><b>%googlemeetname%</b></p>
<p>Quando: %eventdate% %duration% %timezone%</p>
<p>Entre pela página da atividade: %url%</p>';
$string['emailcontent_desc'] = 'O texto do lembrete que os alunos recebem antes de cada aula. O Moodle troca estes códigos pelos dados do aluno e da aula:

* %userfirstname% e %userlastname%: o nome do aluno.
* %coursename%: o curso.
* %googlemeetname%: a atividade.
* %eventdate%: a data da aula.
* %duration%: os horários de início e de término.
* %timezone%: o fuso horário do aluno, que a data e os horários seguem.
* %url%: um link para a atividade.
* %cmid%: o número da atividade, para montar um link próprio.

Se o campo estiver vazio, é usado o texto do próprio plugin, no idioma de cada aluno.';
$string['enableai'] = 'Habilitar recursos de IA';
$string['enableai_desc'] = 'Permite que os professores com a devida permissão analisem gravações com o Google Gemini. Exige a "Chave de API do Gemini".

* O que é enviado: a transcrição, o título e a duração da gravação, e o "Contexto de ensino para a IA".
* O vídeo em si só é enviado quando não há transcrição e um professor usa "Transcrever a partir do vídeo".
* Com ela desligada, nada é enviado, e o que já foi gerado permanece nas atividades.

As transcrições podem conter nomes e falas das pessoas: confira antes os termos do seu plano do Gemini, porque alguns planos permitem que o Google use os dados.';
$string['entertheroom'] = 'Entrar na aula ao vivo';
$string['event_ai_analysis_reviewed'] = 'Análise de IA publicada para os alunos';
$string['event_ai_analysis_updated'] = 'Análise de IA atualizada';
$string['event_attendance_participant_linked'] = 'Participante do Meet vinculado a um usuário';
$string['event_attendance_participant_unlinked'] = 'Participante do Meet desvinculado de um usuário';
$string['event_countdown_started'] = 'Iniciada';
$string['event_countdown_starts_in_prefix'] = 'Começa em';
$string['event_google_account_connected'] = 'Conta Google conectada';
$string['event_google_account_refused'] = 'Conexão da conta Google de outra pessoa recusada';
$string['event_google_account_removed'] = 'Conta Google removida';
$string['event_live_announcement'] = 'A aula ao vivo começou.';
$string['event_no_upcoming'] = 'Nenhuma aula ao vivo agendada';
$string['event_participation_downloaded'] = 'Participação baixada';
$string['event_questions_changed'] = 'Questões de prática alteradas';
$string['event_recording_deleted'] = 'Gravação excluída permanentemente';
$string['event_recording_linked'] = 'Gravação vinculada manualmente';
$string['event_recording_notes_reviewed'] = 'Anotações do Meet liberadas ou retiradas';
$string['event_recording_restored'] = 'Gravação restaurada da lixeira';
$string['event_recording_trashed'] = 'Gravação movida para a lixeira';
$string['event_recording_unlinked'] = 'Gravação desvinculada';
$string['event_recording_updated'] = 'Gravação atualizada';
$string['event_recordings_bulk_trashed'] = 'Gravações movidas em massa para a lixeira';
$string['event_started_ago'] = 'Começou há {$a}';
$string['event_starts_in'] = 'Começa em {$a}';
$string['event_status_cancelled'] = 'Cancelada';
$string['event_status_live'] = 'Ao vivo agora';
$string['event_status_scheduled'] = 'Agendada';
$string['event_status_soon'] = 'Começa em breve';
$string['event_sync_requested'] = 'Sincronização com o Google Drive solicitada';
$string['event_time_days'] = '{$a}d';
$string['event_time_hours'] = '{$a}h';
$string['event_time_minutes'] = '{$a} min';
$string['eventdate'] = 'Data da aula';
$string['eventdetails'] = 'Detalhes da aula';
$string['eventroomcreated'] = 'Sala do Meet criada';
$string['eventroomentered'] = 'Sala ao vivo acessada';
$string['extraminutes'] = 'Duração mínima de uma gravação da aula (minutos)';
$string['extraminutes_desc'] = 'A menor duração, em minutos, para que uma gravação conte como aula, de 0 a 60.

* Uma gravação que dura pelo menos isso e coincide com o horário agendado da aula é uma gravação da aula.
* Uma mais curta, ou feita totalmente fora do horário agendado, vai para "Outros vídeos desta reunião". Os alunos não a veem até que um professor a mostre, e ela nunca conta como aula.
* Uma gravação cujos horários o Google não informa continua sendo uma gravação da aula.

**Exemplo**: com 2, um teste de microfone de 40 segundos vai para os outros vídeos.

O que um professor move manualmente fica onde ele colocou.';
$string['fetch_attendance_task'] = 'Ler a presença real do Google Meet';
$string['from'] = 'das';
$string['geminiapikey'] = 'Chave de API do Gemini';
$string['geminiapikey_desc'] = 'A chave que identifica este site no Google Gemini. Sem ela, os recursos de IA ficam desligados. Crie uma no [Google AI Studio](https://aistudio.google.com/app/apikey); os limites de uso e eventuais custos são os do projeto dela.';
$string['googleaccount_back'] = 'Voltar para {$a}';
$string['googleaccount_busy'] = 'Esta conta Google está sendo alterada agora. Tente novamente em alguns segundos.';
$string['googleaccount_cancelled'] = 'Nada foi conectado. Conecte a conta que você usa no Google Meet, uma que seja só sua.';
$string['googleaccount_confirm_no'] = 'Não conectar';
$string['googleaccount_confirm_text'] = 'No Google, você escolheu {$a}. Conecte só se ninguém mais usa esta conta: toda aula em que alguém entrar com ela conta como sua.';
$string['googleaccount_confirm_title'] = 'Esta conta é só sua?';
$string['googleaccount_confirm_yes'] = 'Sim, conectar';
$string['googleaccount_connect'] = 'Conectar uma conta Google';
$string['googleaccount_connect_another'] = 'Conectar outra conta Google';
$string['googleaccount_connect_note'] = 'O Google pergunta qual conta usar. O Moodle guarda o endereço de e-mail e o número dela no Google, e não tem acesso às suas mensagens, arquivos ou agenda.';
$string['googleaccount_connected'] = 'Conta Google conectada. A presença reconhece você por ela em todas as atividades e procura você nas aulas já lidas.';
$string['googleaccount_contested'] = 'Outra pessoa daqui também tem esta conta, por isso a presença não a usa. Fale com o administrador do site.';
$string['googleaccount_contested_other'] = 'Outra pessoa também tem esta conta, por isso a presença não a usa.';
$string['googleaccount_expired'] = 'O tempo para confirmar acabou, ou a confirmação já foi usada. Conecte a conta novamente.';
$string['googleaccount_gone'] = 'Esta conta não está mais aqui.';
$string['googleaccount_how_connect'] = 'Conectada aqui em {$a}';
$string['googleaccount_how_login'] = 'Usada para entrar neste site com o Google, em {$a}';
$string['googleaccount_how_site'] = 'Vinculada no login do site';
$string['googleaccount_how_site_other'] = 'Vinculada no login do site, e só é desvinculada lá';
$string['googleaccount_intro'] = 'A presença das aulas ao vivo conhece as pessoas pela conta Google, nunca pelo endereço de e-mail. Conecte uma vez a conta que você usa no Google Meet, e ela reconhece você em todas as atividades deste site.';
$string['googleaccount_intro_other'] = 'A presença das aulas ao vivo reconhece {$a} por estas contas Google. Remova a que for de outra pessoa. Só a própria pessoa pode conectar uma conta.';
$string['googleaccount_intro_other_none'] = 'A presença das aulas ao vivo não reconhece {$a} por nenhuma conta Google. Só a própria pessoa pode conectar uma.';
$string['googleaccount_line_another'] = 'A presença reconhece você por {$a->known}. Para ela reconhecer você com {$a->invited}, conecte essa conta também.';
$string['googleaccount_line_known'] = 'A presença reconhece você por {$a}.';
$string['googleaccount_line_login'] = 'A presença reconhece você pela conta Google vinculada ao seu login.';
$string['googleaccount_line_unknown'] = 'A presença ainda não conhece a sua conta Google.';
$string['googleaccount_line_unused'] = 'A presença não está usando a sua conta Google. A página das suas contas diz por quê.';
$string['googleaccount_loggedinas'] = 'Você entrou como outra pessoa. As contas Google de alguém só são vistas e alteradas no próprio login.';
$string['googleaccount_manage'] = 'Gerenciar suas contas Google';
$string['googleaccount_noaddress'] = 'Uma conta Google';
$string['googleaccount_none'] = 'Você ainda não conectou uma conta Google.';
$string['googleaccount_notconfirmed'] = 'O Google não confirmou a conta, por isso nada foi conectado. Você pode tentar novamente.';
$string['googleaccount_notice'] = 'A conta Google {$a} foi conectada a você, e a presença das aulas ao vivo reconhece você por ela. Se não foi você, remova a conta na página abaixo.';
$string['googleaccount_notyours'] = 'Só a própria pessoa pode conectar uma conta Google.';
$string['googleaccount_remove_effect'] = 'As aulas já lidas mantêm quem foi reconhecido, mesmo depois que uma conta é removida.';
$string['googleaccount_remove_question'] = 'A presença não vai mais reconhecer ninguém por {$a}. As aulas já lidas mantêm quem foi reconhecido.';
$string['googleaccount_remove_question_here'] = 'A conta {$a} sai desta lista, mas continua vinculada no login do site. A presença segue reconhecendo a pessoa por ela até que seja desvinculada lá.';
$string['googleaccount_remove_title'] = 'Remover a conta Google?';
$string['googleaccount_removed'] = 'Conta Google removida. As aulas já lidas mantêm quem foi reconhecido.';
$string['googleaccount_removed_here'] = 'Removida desta lista. A conta continua vinculada no login do site, por isso a presença segue reconhecendo a pessoa por ela até que seja desvinculada lá.';
$string['googleaccount_taken'] = 'Esta conta Google já está conectada a outra pessoa aqui. Se ela é só sua, fale com o administrador do site.';
$string['googleaccount_title'] = 'Contas Google na presença';
$string['googleaccount_unavailable'] = 'A presença deste site não usa contas Google agora, por isso não é possível conectar uma.';
$string['googleaccount_unlinked'] = 'Ela não está mais vinculada ao login do site, por isso a presença não a usa.';
$string['googleeventcreationfailed'] = 'O Google não criou a sala do Meet. A atividade foi salva sem ela: abra a atividade e clique em "Criar a sala" para tentar novamente.';
$string['googlemeet:addinstance'] = 'Adicionar uma nova atividade Google Meet™ para Moodle';
$string['googlemeet:editrecording'] = 'Editar as gravações';
$string['googlemeet:generateai'] = 'Gerar análise de IA para gravações';
$string['googlemeet:holdroom'] = 'Criar e configurar a sala do Google Meet do próprio grupo';
$string['googlemeet:manageattendance'] = 'Gerenciar presença';
$string['googlemeet:managequestions'] = 'Gerenciar as questões de prática das gravações';
$string['googlemeet:removerecording'] = 'Remover as gravações';
$string['googlemeet:subscriberecordings'] = 'Assinar notificações de novas gravações';
$string['googlemeet:syncgoogledrive'] = 'Sincronizar com o Google Drive';
$string['googlemeet:view'] = 'Ver Google Meet™ para Moodle';
$string['googlemeet:viewreports'] = 'Ver o relatório de visualização e prática';
$string['googlemeet:viewstaffattendance'] = 'Ver a presença da equipe do curso';
$string['group'] = 'Para quem é esta atividade';
$string['group_changedenied'] = 'Não foi alterado para quem é esta atividade. Abra as configurações de novo e confira o grupo.';
$string['group_closed'] = 'O grupo desta atividade não está neste curso, por isso só entra quem vê todos os grupos. Escolha nas configurações para quem é a atividade.';
$string['group_copy_note'] = 'Esta atividade é uma cópia e usa a sala da original. Se você escolher outro grupo, ela fica sem sala, e você cria a dela na página da atividade.';
$string['group_everybody'] = 'Todos do curso';
$string['group_frozen'] = 'Esta atividade já tem aulas, gravações ou presença, por isso não dá mais para mudar para quem ela é. Adicione outra atividade para outras pessoas.';
$string['group_gone'] = 'Fechada: o grupo dela não está neste curso';
$string['group_gone_note'] = 'O grupo desta atividade foi excluído ou não veio na restauração. Só entra quem vê todos os grupos. Quem você escolher aqui vai ver as gravações, a presença e os materiais que a atividade já tem.';
$string['group_help'] = 'Quem entra nesta atividade e participa das aulas.

* **Todos do curso**: todos os inscritos, conforme as restrições de acesso.
* **Um grupo**: só os membros dele e os professores que veem todos os grupos. A página, a sala, as gravações, o relatório e a presença ficam fechados para as outras pessoas, inclusive os professores de outros grupos.

**Quando usar cada uma**

* O curso inteiro se reúne junto: "Todos do curso".
* Cada grupo tem a própria aula, em outro horário ou com outro professor: uma atividade para cada grupo.

**Exemplo**: um curso tem os grupos Manhã e Noite. Adicione a atividade "Aula · Manhã" para o primeiro e "Aula · Noite" para o segundo. O professor da noite não vê as gravações da manhã.

Depois da primeira aula, gravação ou presença, isso não muda mais. O professor do grupo que não edita o curso pode ficar com a sala: escolha "Criar a sala depois", e ele cria a sala na página da atividade, com a própria conta Google. Depois ele sincroniza as gravações e define as regras da reunião. Uma sala criada por outra pessoa fica na conta dela.';
$string['group_line'] = 'Para o grupo {$a}';
$string['group_notyours'] = 'Escolha um grupo deste curso que você possa ver.';
$string['group_organiser'] = 'A reunião está na conta Google do organizador, que não está neste grupo. Primeiro coloque essa pessoa no grupo ou informe o e-mail de outro organizador.';
$string['group_other'] = 'Esta atividade é só para um grupo do curso, e você não está nele.';
$string['group_roomshared'] = 'Uma atividade de outras pessoas usa esta sala do Google Meet. Cada grupo precisa de uma sala própria.';
$string['groupset'] = 'Grupos';
$string['groupset_account'] = 'As salas criadas aqui ficam na conta Google {$a}, que passa a ser a organizadora.';
$string['groupset_add'] = 'Adicionar atividades para esses grupos';
$string['groupset_add_one'] = 'Adicionar uma atividade para este grupo';
$string['groupset_add_send'] = 'Adicionar atividades';
$string['groupset_add_title'] = 'Atividades para os outros grupos';
$string['groupset_adddenied'] = 'Só quem edita as atividades do curso e vê todos os grupos pode adicionar atividades para os outros grupos, em um site que cria salas do Google Meet.';
$string['groupset_added'] = 'Atividades adicionadas, ainda sem sala: {$a}.';
$string['groupset_all'] = 'Ver as atividades de todos os grupos';
$string['groupset_all_missing'] = 'grupos sem atividade: {$a}';
$string['groupset_busy'] = 'Outra pessoa está adicionando atividades neste curso agora, e nada foi adicionado. Envie a tabela de novo em instantes.';
$string['groupset_change'] = 'Aplicar uma mudança aos outros grupos';
$string['groupset_change_busy'] = 'Outra pessoa está mudando as atividades dos grupos deste curso agora, e nada foi mudado. Tente de novo em instantes.';
$string['groupset_change_cancelled'] = 'Aula cancelada: {$a}';
$string['groupset_change_cancels'] = 'Fica marcada como cancelada: {$a}';
$string['groupset_change_choose'] = 'O que "{$a}" tem e as atividades de outros grupos não têm. Escolha uma mudança: antes de salvar, você vê o que acontece em cada grupo.';
$string['groupset_change_closed'] = 'Está fechada. Primeiro escolha o grupo dela, na página "Grupos".';
$string['groupset_change_col'] = 'O que acontece';
$string['groupset_change_count'] = 'Atividades que mudam: {$a}';
$string['groupset_change_days'] = '{$a->first} a {$a->last}';
$string['groupset_change_denied'] = 'Só quem edita esta atividade e vê todos os grupos do curso pode aplicar as mudanças dela a outros grupos.';
$string['groupset_change_elsewhere'] = 'Só nos outros grupos';
$string['groupset_change_enters'] = 'Entra no cronograma: {$a}';
$string['groupset_change_failed'] = 'Não mudaram, porque algo deu errado: {$a}. Escolha a mudança de novo e envie.';
$string['groupset_change_file'] = 'Arquivo para os alunos: {$a}';
$string['groupset_change_filegoes'] = 'O arquivo sai desta atividade.';
$string['groupset_change_fileout'] = 'Tirar o arquivo: {$a}';
$string['groupset_change_given'] = 'Mudaram: {$a}.';
$string['groupset_change_google'] = 'Onde a atividade tem o evento dela na Google Agenda, ele é atualizado em segundo plano, na conta do organizador, e ninguém recebe mensagem: avise os alunos.';
$string['groupset_change_hadit'] = 'Não há mais nada para mudar em: {$a}.';
$string['groupset_change_hasfile'] = 'O arquivo que ela tem com este nome é substituído.';
$string['groupset_change_hasintro'] = 'Esta descrição é substituída: "{$a}"';
$string['groupset_change_hasperiod'] = 'Ela chama este período de "{$a}".';
$string['groupset_change_hasuntil'] = 'Hoje ela se repete até {$a}.';
$string['groupset_change_hidden'] = 'As atividades que você não pode editar não estão nesta tabela.';
$string['groupset_change_intro'] = 'Descrição';
$string['groupset_change_kept'] = 'As aulas já dadas, as gravações e a presença ficam como estão.';
$string['groupset_change_leaves'] = 'Sai do cronograma: {$a}';
$string['groupset_change_lists'] = 'Listas da página. {$a}';
$string['groupset_change_more'] = '{$a->classes} e mais {$a->count}, a última em {$a->last}';
$string['groupset_change_never'] = 'Não estão aqui: nomes, grupos, horários, salas, regras da reunião, presença, conclusão e restrições de acesso. Mude isso em cada atividade.';
$string['groupset_change_noclass'] = 'Ela não tem aula neste dia, então não há o que cancelar.';
$string['groupset_change_noclasses'] = 'Nenhuma aula entra no cronograma nem sai dele.';
$string['groupset_change_nofile'] = 'Ela não tem este arquivo.';
$string['groupset_change_nointro'] = 'Ela não tem descrição.';
$string['groupset_change_note'] = 'O que você muda aqui vale só para esta atividade. Para aplicar também aos outros grupos, salve e abra "Grupos".';
$string['groupset_change_nothing'] = 'Não há nenhuma mudança desta atividade para aplicar aos outros grupos agora.';
$string['groupset_change_now'] = 'Hoje ela tem: {$a}';
$string['groupset_change_over'] = 'Esta mudança não pode mais ser aplicada aos outros grupos. Talvez eles já a tenham.';
$string['groupset_change_period'] = 'Sem aula: {$a}';
$string['groupset_change_periodout'] = 'Tirar o período de exclusão: {$a}';
$string['groupset_change_reminders'] = 'Lembretes. {$a}';
$string['groupset_change_same'] = 'Nada para mudar aqui.';
$string['groupset_change_search'] = 'Busca de gravações. {$a}';
$string['groupset_change_send'] = 'Aplicar aos grupos marcados';
$string['groupset_change_single'] = 'Ela tem uma única data, então isto não vale para ela.';
$string['groupset_change_sitevalue'] = 'valor do site';
$string['groupset_change_stale'] = 'Não mudaram, porque algo foi mudado depois que você abriu a página: {$a}. Escolha a mudança de novo para ver como está agora.';
$string['groupset_change_ticked'] = 'Um grupo só já vem marcado quando nada do que ele tem é substituído ou retirado.';
$string['groupset_change_until'] = 'Repetir até: {$a}';
$string['groupset_change_wrong'] = 'Ela não pode ter isto. {$a}';
$string['groupset_changed'] = 'As atividades do curso mudaram enquanto você preenchia, e nada foi adicionado. Confira os nomes e as datas e envie a tabela de novo.';
$string['groupset_choosegroup'] = 'Escolher o grupo dela';
$string['groupset_closed_note'] = 'Há atividades fechadas aqui. Se uma delas é de um dos grupos abaixo, escolha o grupo nas configurações dela em vez de adicionar outra atividade.';
$string['groupset_col_activity'] = 'Atividade';
$string['groupset_col_group'] = 'Grupo';
$string['groupset_col_next'] = 'Próxima aula';
$string['groupset_col_recording'] = 'Última gravação';
$string['groupset_col_room'] = 'Sala';
$string['groupset_complete'] = 'Todos os grupos já têm uma atividade aqui.';
$string['groupset_copied'] = 'Tudo o que você não vê aqui é copiado de "{$a}": a descrição, os arquivos, os avisos, as restrições, as regras da reunião e os feriados. As aulas canceladas não são copiadas. As novas atividades começam sem sala: o professor de cada grupo cria a dele, ou você cria, na página "Grupos".';
$string['groupset_copy'] = 'Ainda tem a sala de outra atividade';
$string['groupset_criteria_any'] = 'Em "Conclusão de curso", selecione a atividade de cada grupo e escolha "{$a}": para cada membro desses grupos, basta então a atividade do próprio grupo. Uma atividade que não aparece lá precisa primeiro do acompanhamento de conclusão ligado.';
$string['groupset_criteria_closed'] = 'A conclusão deste curso depende de atividades em que nenhum aluno entra, porque o grupo delas não está neste curso: {$a}.';
$string['groupset_criteria_left'] = 'Das atividades selecionadas, a conclusão deste curso pede só uma. Estas não estão selecionadas, e as pessoas dos grupos delas não conseguem cumprir essa condição: {$a}.';
$string['groupset_criteria_locked'] = 'As condições estão bloqueadas, porque alguém já cumpriu uma delas, e desbloqueá-las exclui os dados de conclusão do curso.';
$string['groupset_criteria_many'] = 'Para concluir este curso, todos precisam concluir todas estas atividades, e cada uma é só para um grupo: {$a}. Só quem está em todos esses grupos consegue concluir o curso.';
$string['groupset_criteria_one'] = 'Para concluir este curso, todos precisam concluir "{$a}", que é só para um grupo. Ninguém fora desse grupo consegue concluir o curso.';
$string['groupset_criteria_open'] = 'Abrir "Conclusão de curso"';
$string['groupset_criteria_remove'] = 'Em "Conclusão de curso", não selecione atividades que são só para um grupo.';
$string['groupset_criteria_reopen'] = 'Escolha o grupo nas configurações da atividade ou não a selecione em "Conclusão de curso".';
$string['groupset_criteria_select'] = 'Em "Conclusão de curso", selecione estas também. Uma atividade que não aparece lá precisa primeiro do acompanhamento de conclusão ligado.';
$string['groupset_denied'] = 'Só quem vê todos os grupos do curso pode abrir esta página.';
$string['groupset_elsewhere'] = 'tem outra atividade: {$a}';
$string['groupset_failed'] = 'A atividade deste grupo não foi adicionada, nem as que vinham depois dela: {$a}. Adicione de novo atividades para os grupos que ainda não têm uma.';
$string['groupset_followers'] = 'Estas partes do curso só abrem quando a atividade anterior é concluída, e com as novas atividades ela passaria a ser a de outro grupo: {$a}. Antes de adicionar, escolha a atividade pelo nome nas restrições de acesso delas.';
$string['groupset_foreverybody'] = '"{$a}" é para todos do curso e continua assim: as pessoas de todos os grupos seguem entrando nela.';
$string['groupset_foreverybody_choose'] = 'Se ela deve ser de um grupo só, primeiro <a href="{$a}">escolha o grupo nas configurações dela</a>.';
$string['groupset_hidden'] = 'Um grupo que você não pode ver';
$string['groupset_login'] = 'Faça login na sua conta Google para criar as salas que faltam. Essa conta passa a ser a organizadora delas.';
$string['groupset_missing'] = 'Grupos sem atividade aqui';
$string['groupset_noclass'] = 'Nenhuma aula por vir';
$string['groupset_none'] = 'Escolha pelo menos um grupo.';
$string['groupset_noroom'] = 'Ainda sem sala';
$string['groupset_notcopyable'] = 'As restrições de acesso desta atividade usam um tipo que está desativado neste site, por isso não podem ser dadas aos outros grupos. Exclua essa restrição nas configurações da atividade ou peça ao administrador do site que ative o tipo de novo.';
$string['groupset_organiser'] = 'Organizador: {$a}';
$string['groupset_ready'] = 'Pronta';
$string['groupset_restricted'] = 'As restrições de acesso desta atividade citam um agrupamento ou outro grupo. Elas são copiadas como estão e podem deixar um grupo de fora. Confira-as em cada nova atividade.';
$string['groupset_rules'] = 'Começa com:';
$string['groupset_samename'] = 'Outra atividade do Google Meet deste curso, ou outro grupo desta tabela, tem este nome, e uma gravação encontrada pelo nome não seria de nenhum dos dois. Escreva outro nome.';
$string['groupset_skipped'] = 'Não adicionadas, porque estes grupos já têm uma atividade aqui ou não participam mais de atividades: {$a}.';
$string['guestallgroups'] = 'Convidar também os professores que veem todos os grupos';
$string['guestallgroups_help'] = 'Se os professores que veem todos os grupos também são convidados para a reunião deste grupo.

* Desligado, só as pessoas do grupo, inclusive os professores dele, entram sem pedir. Os outros professores precisam pedir para entrar.
* Ligado, esses professores entram sem pedir, e a aula aparece no Google Agenda deles.

**Exemplo**: um coordenador visita a aula de cada grupo de vez em quando. Deixe desligado, e ele pede para entrar no dia. Ligue se ele vai a todas as aulas.';
$string['hero_campus_calendar_link'] = 'Ver no calendário do campus';
$string['hero_full_schedule_link'] = 'Ver cronograma completo';
$string['hero_next_classes'] = 'Próximas aulas';
$string['hero_progress_title'] = 'Seu progresso';
$string['hero_recorded_count'] = '{$a} aulas gravadas';
$string['hide'] = 'Ocultar';
$string['holidayenddate'] = 'Data de término';
$string['holidayname'] = 'Nome (opcional)';
$string['holidayname_placeholder'] = 'por exemplo, recesso de fim de ano';
$string['holidayperiods'] = 'Períodos de exclusão';
$string['holidayperiods_help'] = 'Períodos sem aula, como o recesso: a série não cria nenhuma aula nesses dias, incluídos o primeiro e o último. Exigem que "Série de aulas" esteja ligada.

**Exemplo**: de 21 de dezembro a 4 de janeiro, a próxima aula é a primeira depois de 4 de janeiro. Para cancelar uma única aula e mantê-la no cronograma com um motivo, use "Aulas canceladas".';
$string['holidaystartdate'] = 'Data de início';
$string['hub_ai_generated_note'] = 'Gerado com IA a partir da gravação da aula. Confira com os materiais do seu curso.';
$string['hub_back_to_recordings'] = 'Voltar às aulas gravadas';
$string['hub_chapters_heading'] = 'Capítulos';
$string['hub_chapters_hint_seek'] = 'Selecione um para ir a esse momento.';
$string['hub_cta_materials_button'] = 'Ver os materiais da aula';
$string['hub_cta_practice_button'] = 'Iniciar prática';
$string['hub_cta_practice_text'] = '{$a} questões no estilo de prova sobre esta aula.';
$string['hub_cta_practice_title'] = 'Teste-se';
$string['hub_duration_label'] = 'Duração';
$string['hub_keypoint_check_aria'] = 'Marcar o ponto-chave {$a} como revisado';
$string['hub_keypoints_hint'] = 'Marque cada ponto quando o dominar. Suas marcações são salvas na sua conta.';
$string['hub_keypoints_reviewed'] = '{$a->done} de {$a->total} revisados';
$string['hub_lesson_nav_aria'] = 'Navegação entre aulas';
$string['hub_meta_chapters'] = '{$a} capítulos';
$string['hub_next_lesson'] = 'Próxima aula';
$string['hub_notes_origin'] = 'Anotações que o Google Meet fez automaticamente durante esta aula. Elas só existem para aulas em que “Fazer anotações” estava ativado, por isso esta aba não aparece em todas as aulas.';
$string['hub_opens_new_tab'] = 'abre em uma nova aba';
$string['hub_player_fallback_link'] = 'Abrir no Google Drive';
$string['hub_player_fallback_text'] = 'O vídeo não carrega?';
$string['hub_player_help_why'] = 'Por que isso acontece?';
$string['hub_previous_lesson'] = 'Aula anterior';
$string['hub_print_summary'] = 'Imprimir resumo';
$string['hub_read_less'] = 'Mostrar menos';
$string['hub_read_more'] = 'Ler mais';
$string['hub_resume_chapter'] = 'Continuar com o capítulo “{$a->title}” ({$a->time})';
$string['hub_resume_note'] = 'O último ponto que você abriu a partir daqui.';
$string['hub_resume_time'] = 'Continuar em {$a}';
$string['hub_study_aside_aria'] = 'Estudar esta aula';
$string['hub_tab_drafts'] = '{$a} rascunho';
$string['hub_tab_materials'] = 'Materiais';
$string['hub_tab_notes_meet'] = 'Anotações do Meet';
$string['hub_tab_questions'] = 'Questões';
$string['hub_tab_summary'] = 'Resumo';
$string['hub_tab_transcript'] = 'Transcrição';
$string['hub_tabs_aria'] = 'Conteúdo da aula';
$string['hub_topic_link_aria'] = 'Ver as aulas sobre {$a}';
$string['hub_topics_hint'] = 'Toque em um tópico para ver todas as aulas em que ele aparece.';
$string['index_myprogress'] = 'Meu progresso';
$string['index_myprogress_value'] = '{$a->watched} de {$a->total} assistidas ({$a->pct}%)';
$string['index_nextsession'] = 'Próxima aula';
$string['index_nextsession_live'] = 'Ao vivo agora';
$string['index_nextsession_none'] = 'Nenhuma aula agendada';
$string['index_recordings'] = 'Gravações';
$string['invalideventenddate'] = 'Esta data não pode ser anterior à "Data da aula"';
$string['invalideventendtime'] = 'O horário de término deve ser posterior ao horário de início';
$string['invalidholidayenddate'] = 'A data de término de um período de exclusão não pode ser anterior à data de início';
$string['invalidissuerid'] = 'O serviço OAuth selecionado nas configurações do "Google Meet™ para Moodle" não é um serviço do Google';
$string['invalidstoredurl_editor'] = 'A URL do Google Meet armazenada para esta atividade é inválida, então o botão de entrada está oculto. Os alunos ainda podem ver as gravações. <a href="{$a}">Edite as configurações da atividade</a> para corrigi-la.';
$string['isnotcreatoremail'] = 'Somente a conta Google do organizador pode sincronizar as gravações. Entre com ela. Quem edita a atividade também pode mudar o e-mail do organizador nas configurações dela.';
$string['issuerid'] = 'Serviço OAuth';
$string['issuerid_desc'] = 'O serviço do Google que o Moodle usa para acessar o Google Agenda e o Google Drive, criado em "Administração do site > Servidor > Serviços OAuth 2". Enquanto nenhum for escolhido, ninguém consegue vincular uma conta Google e nenhuma sala pode ser criada.

No projeto do Google Cloud, ative a Google Calendar API, a Google Drive API e a Google Meet API.

[Como configurar o serviço do Google](https://github.com/uaiblaine/moodle-mod_googlemeet#google-cloud-setup)';
$string['lastsync'] = 'Última sincronização:';
$string['length_dayshours'] = '{$a->days} d {$a->hours} h';
$string['length_hours'] = '{$a} h';
$string['length_hoursminutes'] = '{$a->hours} h {$a->minutes} min';
$string['lesson_has_test'] = 'Teste de prática';
$string['linkrecording'] = 'Vincular gravação do Drive';
$string['linkrecording_alreadylinked'] = 'Este vídeo já está nesta atividade.';
$string['linkrecording_badlink'] = 'Este não é o link de um arquivo do Google Drive. Abra o vídeo no Google Drive e copie o link dele.';
$string['linkrecording_busy'] = 'As gravações desta atividade estão sendo sincronizadas. Tente de novo em alguns minutos.';
$string['linkrecording_done'] = 'Gravação vinculada à aula de {$a}. A transcrição e as anotações são procuradas em segundo plano.';
$string['linkrecording_done_nosession'] = 'Gravação vinculada. A transcrição e as anotações são procuradas em segundo plano.';
$string['linkrecording_found'] = '{$a} vídeos encontrados.';
$string['linkrecording_found_one'] = '1 vídeo encontrado.';
$string['linkrecording_intrash'] = 'Este vídeo está na lixeira desta atividade: restaure-o por lá.';
$string['linkrecording_intro'] = 'Use quando a sincronização não encontrar a gravação de uma aula. O vídeo continua no seu Google Drive e é reproduzido de lá.';
$string['linkrecording_loggedinas'] = 'Você está usando o acesso de outra pessoa, e isto mostraria o Google Drive dela. Só ela pode vincular uma gravação.';
$string['linkrecording_more'] = 'Só os {$a} vídeos mais recentes são exibidos. Pesquise pelo nome para encontrar um mais antigo.';
$string['linkrecording_none'] = 'Nenhum vídeo foi salvo no seu Google Drive nos dias desta aula. Pesquise pelo nome ou cole o link do vídeo.';
$string['linkrecording_none_name'] = 'Nenhum vídeo encontrado no seu Google Drive.';
$string['linkrecording_nosession'] = 'Nenhuma das aulas';
$string['linkrecording_notfound'] = 'A conta Google do organizador não tem acesso a este arquivo, ou ele está na lixeira do Google Drive.';
$string['linkrecording_notowner'] = 'Este arquivo pertence a outra conta Google. Só é possível vincular vídeos do organizador.';
$string['linkrecording_notready'] = 'O Google Drive ainda está processando este vídeo. Tente de novo mais tarde.';
$string['linkrecording_notvideo'] = 'Este arquivo não é um vídeo.';
$string['linkrecording_outage'] = 'O Google Drive não respondeu. Tente de novo em alguns minutos.';
$string['linkrecording_search'] = 'Nome ou link do vídeo';
$string['linkrecording_search_info'] = 'Deixe em branco para ver os vídeos salvos até 2 dias antes ou depois da aula.';
$string['linkrecording_searching'] = 'Procurando no seu Google Drive…';
$string['linkrecording_session'] = 'Aula';
$string['linkrecording_session_none'] = '{$a} (sem gravação)';
$string['linkrecording_submit'] = 'Vincular gravação';
$string['linkrecording_unknownsession'] = 'Esta aula ainda não começou ou não está mais nesta atividade.';
$string['linkrecording_videos'] = 'Vídeos do seu Google Drive';
$string['linkrecording_visible'] = 'Os alunos veem a gravação assim que você a vincular.';
$string['linkrecording_visible_public'] = 'Os alunos veem a gravação assim que você a vincular, e qualquer pessoa que tenha o link do vídeo pode abri-lo no Google Drive.';
$string['list_action_aipanel'] = 'Ver ou gerar análise de IA';
$string['list_action_editai'] = 'Editar análise de IA';
$string['list_action_rename'] = 'Renomear';
$string['list_action_trash'] = 'Mover para a lixeira';
$string['list_actions'] = 'Ações';
$string['list_actions_aria'] = 'Ações para "{$a}"';
$string['list_teacherstats_completed'] = 'Assistida por completo: {$a}';
$string['list_teacherstats_none'] = 'Nenhum aluno a abriu ainda';
$string['list_teacherstats_opened'] = '{$a} alunos a abriram';
$string['list_teacherstats_opened_one'] = '{$a} aluno a abriu';
$string['loading'] = 'Carregando';
$string['loggedinaccount'] = 'Conta Google conectada';
$string['logintoaccount'] = 'Faça login na sua conta Google';
$string['logintoyourgoogleaccount'] = 'Faça login na sua conta Google para que o Moodle crie a sala do Google Meet para você';
$string['logout'] = 'Sair';
$string['makerecordingspublic'] = 'Compartilhar as gravações com qualquer pessoa que tenha o link';
$string['makerecordingspublic_desc'] = 'Permite que os alunos assistam no Moodle aos vídeos guardados no Google Drive do organizador.

* **Ligada**: uma gravação que os alunos podem ver é compartilhada no Google Drive com "qualquer pessoa com o link" quando fica visível. Quando nenhuma atividade a mostra mais aos alunos, o plugin retira o compartilhamento que ele mesmo deu; o que foi dado por outra pessoa não é alterado.
* **Desligada**: nada é compartilhado. Só as contas Google com acesso ao arquivo, normalmente apenas a do organizador, conseguem assistir.

**Quando usar cada uma**

* Os alunos não têm conta Google da instituição: ligada.
* As gravações mostram pessoas que não devem ser vistas fora do curso, e o organizador dá o acesso no Google Drive: desligada.

Enquanto uma gravação está compartilhada, quem tiver o link pode assistir a ela sem entrar no Moodle.';
$string['manage'] = 'Gerenciar';
$string['material_saved'] = 'Materiais salvos';
$string['materials_empty_teacher'] = 'Ainda não há materiais; adicione o primeiro.';
$string['materials_invalidrecording'] = 'Escolha uma gravação para gerenciar seus materiais.';
$string['materials_manage'] = 'Gerenciar materiais';
$string['materials_more'] = '+{$a} mais';
$string['materials_more_aria'] = 'Ver mais {$a} materiais';
$string['materials_none'] = 'Não há materiais disponíveis para esta gravação.';
$string['materials_upload'] = 'Materiais';
$string['maxrecordings'] = 'Gravações por página';
$string['maxrecordings_help'] = 'Quantas gravações de aula cada página da lista mostra, de 1 a 20. As demais vão para as páginas seguintes.

* "Outros vídeos desta reunião" são listados à parte e não contam aqui.
* O aplicativo Moodle tem seu próprio tamanho de página.

**Exemplo**: 30 gravações com 12 aqui formam três páginas.';
$string['maxsyncattempts'] = 'Máximo de tentativas de sincronização';
$string['maxsyncattempts_desc'] = 'Quantas vezes o Moodle procura a gravação de uma aula antes de parar e avisar os professores, uma única vez. No mínimo 1.

* Uma tentativa conta quando a busca foi feita e não encontrou gravação daquela aula.
* Não conta enquanto o Google Meet ainda está salvando a gravação, nem quando não é possível acessar o Google.

**Exemplo**: com 3 tentativas e intervalo de 10800 segundos, uma aula procurada pela primeira vez à meia-noite é tentada de novo às 3h e às 6h.

Depois disso, o organizador ainda pode sincronizar manualmente.';
$string['maxupcomingevents'] = 'Próximas aulas exibidas';
$string['maxupcomingevents_help'] = 'Quantas das próximas aulas a página da atividade e o aplicativo Moodle mostram, de 1 a 10. O cronograma completo continua disponível na página da atividade.

**Exemplo**: com 3 e aulas às segundas e quartas, os alunos veem a segunda, a quarta e a segunda seguinte.';
$string['meetingaccess'] = 'Quem pode entrar sem pedir';
$string['meetingaccess_closedelsewhere'] = 'Outra atividade usa esta sala do Google Meet e a fechou para quem não participa dela. Os alunos desta atividade podem precisar pedir para entrar.';
$string['meetingaccess_desc'] = 'Permite que o organizador de uma atividade feche a sala do Google Meet para quem não participa dela, pelo formulário da atividade.

* **Marcado**: o formulário tem a escolha "Quem pode entrar sem pedir". Ela começa em "Não alterar", então nenhuma sala é fechada até alguém escolher.
* **Desmarcado**: a escolha não aparece. As salas fechadas antes voltam a abrir, e as pessoas que o plugin convidou saem dos eventos.

**Quando usar**

* Os links das aulas circulam fora dos cursos: marque.
* As aulas são abertas a quem tiver o link: deixe desmarcado.

Marcar envia ao Google os endereços de e-mail das pessoas dessas atividades, como convidadas do evento na agenda do organizador. Exige mais uma permissão do Google, meetings.space.settings, que o Google classifica como não sensível: os organizadores que vincularam a conta antes precisam vinculá-la de novo. O Google pode não oferecer o fechamento à conta do organizador, como é o caso de uma conta pessoal.';
$string['meetingaccess_held'] = 'Esta escolha não está fechando a sala. {$a}';
$string['meetingaccess_held_empty'] = 'A atividade ainda não tem nenhum aluno que possa ser convidado.';
$string['meetingaccess_held_ended'] = 'A última aula já passou. Novas datas na programação voltam a fechá-la.';
$string['meetingaccess_held_event'] = 'O evento foi excluído no Google Agenda, ou é o evento de outra sala.';
$string['meetingaccess_held_hidden'] = 'A atividade ou o curso está oculto para os alunos.';
$string['meetingaccess_held_off'] = 'O site não oferece essa opção.';
$string['meetingaccess_held_organiser'] = 'O organizador não pode mais conduzir esta atividade.';
$string['meetingaccess_held_refused'] = 'O Google Agenda não aceitou os convidados.';
$string['meetingaccess_held_restriction'] = 'A atividade tem uma restrição que não pode virar uma lista de convidados: por papel, por coorte, de outro plugin, ou uma entre várias alternativas.';
$string['meetingaccess_held_site'] = 'A página inicial do site não tem uma lista de participantes.';
$string['meetingaccess_others'] = 'Outras atividades que usam esta sala: {$a}. Se você a fechar, os alunos delas precisam pedir para entrar.';
$string['meetingaccess_state_applied'] = 'A sala está fechada para outras pessoas. Verificado em {$a}.';
$string['meetingaccess_state_notopened'] = 'O Google Meet não abriu a sala. Ela continua fechada para outras pessoas.';
$string['meetingaccess_state_opening'] = 'A sala está sendo aberta para outras pessoas.';
$string['meetingaccess_state_refused'] = 'O Google Meet não fechou a sala: a conta Google do organizador pode não oferecer isso, como é o caso de uma conta pessoal. As pessoas desta atividade estão convidadas, e as outras entram como antes.';
$string['meetingaccess_state_waiting'] = 'As pessoas estão sendo convidadas. A sala é fechada quando elas estiverem na lista.';
$string['meetingaccess_stillclosed'] = 'A sala continua fechada para outras pessoas, até que seja possível abri-la. {$a}';
$string['meetingaccess_you_invited'] = 'Entre com a conta Google {$a}: é a que foi convidada para esta reunião.';
$string['meetingaccess_you_link'] = 'Receber o convite em outra conta Google';
$string['meetingaccess_you_notinvited'] = 'O Moodle não convidou você para esta reunião, então pode ser preciso pedir para entrar.';
$string['meetingguestlimit'] = 'Convidados por reunião';
$string['meetingguestlimit_desc'] = 'Quantos convidados um evento do Google Agenda aceita, contando os que uma pessoa convidou no Google. Acima disso, os professores vêm primeiro, depois quem já foi convidado e depois os outros, em ordem alfabética. O formulário diz quantos ficaram de fora: eles precisam pedir para entrar.

**Exemplo**: com 200 e um curso de 230 pessoas, 30 precisam pedir.

O Google documenta 200 convidados por evento. Aumente só se a edição da sua organização aceitar mais.';
$string['meetingguests'] = 'Convidados da reunião';
$string['meetingguests_count'] = 'Convidados: {$a->invited}. Fora da lista: {$a->leftout}.';
$string['meetingguests_log_failed'] = 'não foi possível mudar os convidados da sala {$a}: a conta Google do organizador não pôde ser usada.';
$string['meetingguests_log_givenup'] = 'os convidados da sala {$a} continuam no Google Agenda do organizador. Não foi possível retirá-los por 180 dias, e não haverá novas tentativas.';
$string['meetingguests_log_nopermission'] = 'não foi possível mudar os convidados da sala {$a}: o organizador precisa vincular a conta Google de novo.';
$string['meetingguests_log_refused'] = 'o Google Agenda não aceitou os convidados da sala {$a}.';
$string['meetingrule_access'] = 'Quem pode entrar sem pedir';
$string['meetingrule_access_help'] = 'Quem entra na reunião sem pedir.

* **Não alterar**: a sala fica como está no Google Meet.
* **Só quem participa desta atividade**: todos os inscritos que podem abrir esta atividade são convidados para a reunião, com a conta Google que vincularam ou com o e-mail do Moodle. A sala fica fechada para as outras pessoas, que precisam pedir para entrar.

**Quando usar cada uma**

* O link da aula circula fora do curso: "Só quem participa desta atividade".
* Palestrantes ou outras turmas participam: "Não alterar", ou convide essas pessoas no evento do Google Agenda, onde elas são mantidas.

**Exemplo**: um curso tem 40 alunos. A aula aparece no Google Agenda dos 40, sem e-mail e sem que um veja os outros. Quem recebeu o link de um colega pede para entrar e espera você liberar.

A sala só é fechada depois que as pessoas são convidadas, e a lista acompanha as inscrições e os grupos. Na atividade de um grupo, só o grupo é convidado. Restrições por data, conclusão ou nota que todos precisam cumprir não mudam a lista. Com uma restrição por papel, por coorte, de outro plugin ou com alternativas, e enquanto a atividade está oculta, a sala não é fechada. O Google também pode não oferecer isso à conta do organizador, como é o caso de uma conta pessoal.';
$string['meetingrule_access_on'] = 'Só quem participa desta atividade';
$string['meetingrule_keep'] = 'Não alterar';
$string['meetingrule_notes'] = 'Fazer anotações com o Gemini automaticamente';
$string['meetingrule_notes_help'] = 'Se o Gemini faz anotações sozinho em cada reunião desta sala, em um documento no Google Drive do organizador.

* **Não alterar**: a sala mantém o que o organizador ou a organização definiu no Google.
* **Ativado**: o Gemini faz anotações em toda reunião desta sala.
* **Desativado**: o Gemini só faz anotações quando alguém pede na reunião.

**Quando usar cada opção**

* Os alunos devem ter um resumo de cada aula na aba "Anotações": Ativado.
* O organizador não tem licença do Gemini: Não alterar.
* A organização faz anotações em todas as reuniões, e esta sala não deve ter: Desativado.

Começa quando o organizador ou um coanfitrião entra pelo computador. Voltar para "Não alterar" devolve o que a sala tinha antes.';
$string['meetingrule_off'] = 'Desativado';
$string['meetingrule_on'] = 'Ativado';
$string['meetingrule_recording'] = 'Gravar automaticamente';
$string['meetingrule_recording_help'] = 'Se o Google Meet começa a gravar sozinho em cada reunião desta sala.

* **Não alterar**: a sala mantém o que o organizador ou a organização definiu no Google.
* **Ativado**: toda reunião desta sala é gravada.
* **Desativado**: uma reunião só é gravada quando alguém inicia a gravação nela.

**Quando usar cada opção**

* Toda aula precisa ser gravada, e as pessoas esquecem de iniciar: Ativado.
* A organização grava todas as reuniões, e esta sala não deve ser gravada: Desativado.
* Você já define isso no Google Agenda ou no Google Meet: Não alterar.

Começa quando o organizador ou um coanfitrião entra pelo computador, não quando um aluno entra. O Google recusa quando a edição ou a licença do organizador não inclui gravações; a página da atividade avisa. Voltar para "Não alterar" devolve o que a sala tinha antes.';
$string['meetingrule_state_applied'] = 'Em vigor na sala. Conferido em {$a}.';
$string['meetingrule_state_failed'] = 'Não foi possível usar a conta Google do organizador.';
$string['meetingrule_state_nopermission'] = 'Aguardando o organizador vincular a conta Google de novo.';
$string['meetingrule_state_refused'] = 'O Google Meet não aceitou. A edição ou a licença do organizador pode não incluir este recurso.';
$string['meetingrule_state_waiting'] = 'Ainda não enviado ao Google Meet.';
$string['meetingrule_transcription'] = 'Transcrever automaticamente';
$string['meetingrule_transcription_help'] = 'Se o Google Meet transcreve sozinho o que é dito em cada reunião desta sala.

* **Não alterar**: a sala mantém o que o organizador ou a organização definiu no Google.
* **Ativado**: toda reunião desta sala é transcrita.
* **Desativado**: uma reunião só é transcrita quando alguém inicia a transcrição nela.

**Quando usar cada opção**

* As gravações passam pela análise de IA aqui, que lê a transcrição: Ativado.
* A aula trata de assuntos que não devem ficar por escrito: Desativado.
* Você já define isso no Google Agenda ou no Google Meet: Não alterar.

Começa quando o organizador ou um coanfitrião entra pelo computador, e todos na reunião veem que está ativa. Voltar para "Não alterar" devolve o que a sala tinha antes.';
$string['meetingrules'] = 'Regras da reunião';
$string['meetingrules_changedenied'] = 'Só o organizador ou um administrador do site pode mudar as regras da reunião: elas agem na conta Google do organizador.';
$string['meetingrules_desc'] = 'Permite que o organizador de uma atividade ligue ou desligue a gravação, a transcrição e as anotações do Gemini automáticas na sala do Google Meet, pelo formulário da atividade.

* **Marcado**: as atividades cuja sala foi criada aqui têm uma seção "Regras da reunião" no formulário. Cada regra começa em "Não alterar", então nenhuma sala muda até alguém escolher.
* **Desmarcado**: a seção não aparece. As salas já alteradas ficam como estão.

**Quando usar**

* Os professores esquecem de iniciar a gravação: marque.
* A organização já define isso para todos no Google Workspace: deixe desmarcado.

Exige mais uma permissão do Google, meetings.space.settings, que o Google classifica como não sensível. Os organizadores que vincularam a conta antes de ela ser pedida e usam uma regra precisam vinculá-la de novo. O Google decide o que cada edição e licença permite, e uma regra recusada aparece na atividade e na página de status da sincronização.';
$string['meetingrules_elsewhere'] = 'Outra atividade já define as regras desta sala do Google Meet. Mude-as lá.';
$string['meetingrules_failed'] = 'As regras da reunião não foram enviadas ao Google Meet: não foi possível usar a conta Google do organizador ({$a}). Confira se o organizador ainda está neste curso e tem essa conta vinculada.';
$string['meetingrules_log_notundone'] = 'não foi possível devolver a sala {$a} ao que era antes. O organizador pode mudá-la no Google Meet.';
$string['meetingrules_readonly'] = 'Só o organizador ou um administrador do site muda as regras da reunião.';
$string['meetingrules_refused'] = 'O Google Meet não aceitou estas regras da reunião: {$a}. A edição ou a licença do organizador pode não incluir esses recursos.';
$string['meetingrules_relink'] = 'As regras da reunião desta atividade precisam de mais uma permissão do Google. <a href="{$a}">Desvincule sua conta Google</a> e entre de novo para concedê-la.';
$string['meetingrules_relink_organiser'] = 'As regras da reunião desta atividade aguardam o organizador ({$a}) vincular a conta Google de novo.';
$string['meetingrules_waiting_one'] = '{$a->rule}: {$a->choice}';
$string['meetscope_relink_done'] = 'A conta Google foi desvinculada. Entre de novo para conceder as permissões do Google Meet.';
$string['meetscope_relink_notice'] = 'As gravações são procuradas só pelo nome do arquivo, então uma gravação iniciada fora do horário agendado pode não ser encontrada. Para encontrá-las pelos registros das reuniões do Google Meet, vincule sua conta Google de novo: <a href="{$a}">desvincule a conta Google</a> e depois faça login novamente.';
$string['messageprovider:autosyncfailed'] = 'Google Meet: nenhuma gravação encontrada após a sincronização automática';
$string['messageprovider:googleaccount'] = 'Conta Google conectada a você';
$string['messageprovider:notification'] = 'Lembrete de aula do Google Meet';
$string['messageprovider:recordingavailable'] = 'Gravação do Google Meet disponível';
$string['messageprovider:stalerecurrence'] = 'Aviso de série de aulas abandonada';
$string['minutesbefore'] = 'Minutos antes';
$string['minutesbefore_desc'] = 'Valor inicial das novas atividades: quantos minutos antes de cada aula o último lembrete é enviado. Com 0, esse lembrete não é enviado. Cada atividade pode mudar.

**Exemplo**: com 10, os alunos de uma aula às 19h são lembrados por volta das 18h50.';
$string['minutesbefore_help'] = 'Quantos minutos antes de cada aula o último lembrete é enviado. Com 0, esse lembrete não é enviado.

**Exemplo**: com 10, os alunos de uma aula às 19h são lembrados por volta das 18h50.

Só tem efeito com "Enviar lembretes aos alunos" marcado.';
$string['mobile_chapters'] = 'Capítulos';
$string['mobile_keypoints'] = 'Pontos-chave';
$string['mobile_mark_watched'] = 'Marcar como assistida';
$string['mobile_materials'] = 'Materiais';
$string['mobile_next'] = 'Próxima';
$string['mobile_open_drive'] = 'Assistir no Google Drive';
$string['mobile_page_of'] = 'Página {$a->page} de {$a->pages}';
$string['mobile_prev'] = 'Anterior';
$string['modulename'] = 'Google Meet™ para Moodle';
$string['modulename_help'] = 'Agenda aulas ao vivo em uma sala do Google Meet e traz as gravações para o curso.

* **Sala**: criada na conta Google do professor, com o evento no Google Agenda, ou um endereço colado manualmente.
* **Aulas**: uma única data ou uma série semanal, com períodos de exclusão e datas canceladas, lembretes e um botão para entrar.
* **Gravações**: encontradas no Google Drive do organizador depois de cada aula e listadas com materiais, progresso de visualização e, quando o site os utiliza, resumo de IA, capítulos e questões de prática.

**Quando usar**

* O curso tem aulas ao vivo toda semana e os alunos precisam das gravações depois.
* Uma única aula ao vivo, como uma revisão antes da prova.

Google Meet e o logotipo do Google Meet são marcas registradas do Google LLC.';
$string['modulenameplural'] = 'Atividades do Google Meet™ para Moodle';
$string['name'] = 'Nome';
$string['never'] = 'Nunca';
$string['noeventswithperiod'] = 'Com os dias selecionados e "Repetir a cada", nenhuma aula cai entre as datas escolhidas. Repita com mais frequência ou estenda "Repetir até".';
$string['notes_changed'] = 'Estas anotações mudaram depois que você abriu a página. A página será recarregada para que você leia o novo texto antes de liberá-lo.';
$string['notes_chip'] = 'Não liberadas';
$string['notes_pending_hint'] = 'Leia as anotações (por exemplo, confira se não reproduzem conversas nem dados pessoais de alunos) e libere-as.';
$string['notes_pending_title'] = 'Não liberadas — os alunos ainda não podem ver estas anotações';
$string['notes_release'] = 'Liberar para os alunos';
$string['notes_released_title'] = 'Liberadas — os alunos podem ver estas anotações';
$string['notes_withdraw'] = 'Retirar dos alunos';
$string['notification'] = 'Lembretes';
$string['notify'] = 'Enviar lembretes aos alunos';
$string['notify_desc'] = 'Se as novas atividades começam com os lembretes aos alunos ligados. Cada atividade pode mudar isso, e as existentes mantêm o que têm.';
$string['notify_help'] = 'Envia aos alunos um lembrete antes de cada aula, pelos canais que cada um escolheu nas preferências de notificação.

* Vai para os alunos com inscrição ativa que podem ver a atividade. Os professores não recebem.
* Aulas canceladas não têm lembrete, nem uma atividade ou um curso oculto.
* "Minutos antes" e "Lembrete antecipado" definem quando ele é enviado.

**Exemplo**: com 10 em "Minutos antes" e 24 horas em "Lembrete antecipado", cada aluno recebe uma mensagem na véspera e outra 10 minutos antes da aula.';
$string['notifyhoursbefore'] = 'Lembrete antecipado';
$string['notifyhoursbefore_desc'] = 'Valor inicial das novas atividades: quantas horas antes de cada aula um lembrete antecipado é enviado, além do de "Minutos antes". Cada atividade pode mudar.

* **Desativado**: só o lembrete de "Minutos antes" é enviado.
* **1 a 72 horas**: quanto tempo antes da aula ele é enviado.';
$string['notifyhoursbefore_help'] = 'Um segundo lembrete, enviado algumas horas antes de cada aula, além do de "Minutos antes".

* **Desativado**: só o lembrete de "Minutos antes" é enviado.
* **1 a 72 horas**: quanto tempo antes da aula ele é enviado. Precisa ser anterior a "Minutos antes".

**Quando usar cada uma**

* Aulas semanais, para as quais os alunos precisam se organizar: 24 horas.
* Aulas diárias, em que uma mensagem na véspera seria demais: desativado.

Só tem efeito com "Enviar lembretes aos alunos" marcado.';
$string['notifyhoursbefore_off'] = 'Desativado';
$string['notifyhoursbefore_tooclose'] = 'O lembrete antecipado deve ser enviado antes do lembrete de "Minutos antes". Escolha mais horas ou desative-o.';
$string['notifytask'] = 'Enviar lembretes das aulas do Google Meet';
$string['openindrive'] = 'Abrir no Drive';
$string['or'] = 'ou';
$string['participation_answers'] = '{$a} respostas';
$string['participation_answers_enough'] = '{$a} ou mais';
$string['participation_any_class'] = 'Todas as aulas';
$string['participation_any_group'] = 'Todos os grupos';
$string['participation_any_question'] = 'Todas as questões';
$string['participation_any_student'] = 'Todos os alunos';
$string['participation_attention_inactive'] = 'Sem atividade em {$a} dias';
$string['participation_attention_missed'] = 'Perderam as {$a} últimas aulas';
$string['participation_attention_neverlive'] = 'Nunca vieram ao vivo';
$string['participation_attention_neverrecording'] = 'Nunca assistiram a uma gravação';
$string['participation_badge_missed'] = 'Perdeu as {$a} últimas';
$string['participation_col_answers'] = 'Respostas';
$string['participation_col_attended'] = 'Aulas com presença';
$string['participation_col_came'] = 'Compareceram';
$string['participation_col_class'] = 'Aula';
$string['participation_col_followed'] = 'Ao vivo ou gravação';
$string['participation_col_followed_help'] = 'Quantas das aulas cada aluno acompanhou, de um jeito ou de outro: esteve na aula ao vivo ou assistiu à gravação dela.

* **Só contam as aulas com presença lida.** Uma que ainda aguarda a leitura, ou que o Google não soube informar, não baixa o número de ninguém.
* **Aulas de antes da inscrição** só contam para quem assistiu a elas.
* **"Em parte"** é menos da metade da aula ao vivo, que conta, ou uma gravação só iniciada, que não conta.

**Exemplo:** "12 de 15" é um aluno que esteve em 9 aulas ao vivo e assistiu à gravação de outras 3.';
$string['participation_col_last'] = 'Última atividade';
$string['participation_col_late'] = 'Atraso médio';
$string['participation_col_length'] = 'Duração da gravação';
$string['participation_col_live'] = 'Ao vivo';
$string['participation_col_median'] = 'Tempo mediano';
$string['participation_col_practice'] = 'Prática';
$string['participation_col_recording'] = 'Gravação';
$string['participation_col_recordings'] = 'Gravações';
$string['participation_col_recordings_help'] = 'Quais gravações contam como assistidas: aquelas em que o aluno assistiu a 60% do vídeo ou a 8 minutos, o que vier antes.

* **"Marcar como assistida"** é uma anotação do próprio aluno e não conta.
* **Gravações ocultas para os estudantes** não entram em nenhum número.

**Exemplo:** em uma gravação de 1 hora bastam 8 minutos; em uma de 5 minutos, bastam 3.';
$string['participation_col_strip'] = 'Últimas {$a} aulas';
$string['participation_col_student'] = 'Aluno';
$string['participation_col_time'] = 'Tempo ao vivo';
$string['participation_col_title'] = 'Título';
$string['participation_col_unmatched'] = 'Não associados';
$string['participation_col_watched'] = 'Viram a gravação';
$string['participation_col_wrong'] = 'Erraram';
$string['participation_columns'] = 'Colunas';
$string['participation_columns_apply'] = 'Mostrar estas colunas';
$string['participation_columns_default'] = 'Colunas padrão';
$string['participation_correct'] = '{$a}% certas';
$string['participation_count_class'] = '{$a} aula';
$string['participation_count_classes'] = '{$a} aulas';
$string['participation_count_people'] = '{$a} pessoas';
$string['participation_count_person'] = '{$a} pessoa';
$string['participation_count_question'] = '{$a} questão';
$string['participation_count_questions'] = '{$a} questões';
$string['participation_count_student'] = '{$a} aluno';
$string['participation_count_students'] = '{$a} alunos';
$string['participation_days_ago'] = 'há {$a} dias';
$string['participation_empty_classes'] = 'Ainda não há aulas passadas.';
$string['participation_empty_questions'] = 'Nenhuma questão de prática foi respondida ainda.';
$string['participation_empty_staff'] = 'Ninguém da equipe participa desta atividade ainda.';
$string['participation_empty_students'] = 'Nenhum aluno participa desta atividade ainda.';
$string['participation_facet_attention'] = 'Precisa de atenção';
$string['participation_facet_followed'] = 'Aulas acompanhadas';
$string['participation_facet_note'] = 'Muda os números, não a lista.';
$string['participation_facet_pending'] = 'Para resolver';
$string['participation_facet_period'] = 'Aulas consideradas';
$string['participation_facet_reading'] = 'Leitura da presença';
$string['participation_facet_recording'] = 'Gravação';
$string['participation_facet_students'] = 'Alunos de';
$string['participation_facet_when'] = 'Período';
$string['participation_facet_wrong'] = 'Quanto erraram';
$string['participation_filter_remove'] = 'Remover o filtro';
$string['participation_followed_few'] = 'Menos da metade';
$string['participation_followed_half'] = 'De metade a três quartos';
$string['participation_followed_most'] = 'Três quartos ou mais';
$string['participation_hours'] = '{$a->h} h {$a->min} min';
$string['participation_in_force'] = 'Filtros em vigor';
$string['participation_live_for'] = 'Ao vivo, {$a->time} de {$a->length}';
$string['participation_map_note'] = 'As {$a->shown} aulas mais recentes de {$a->total}. Para outras, use o filtro "Aulas consideradas"; o arquivo tem todas.';
$string['participation_minutes'] = '{$a} min';
$string['participation_never_live'] = 'Não esteve em nenhuma aula ao vivo';
$string['participation_never_practised'] = 'Nunca praticou';
$string['participation_newest_first'] = 'A aula mais recente vem primeiro.';
$string['participation_no_recording'] = 'Sem gravação';
$string['participation_not_a_session'] = 'Gravação sem aula agendada';
$string['participation_nothing_counted'] = 'Nenhuma aula para contar';
$string['participation_nothing_matches'] = 'Nada corresponde';
$string['participation_nothing_matches_help'] = 'Remova um filtro ou a busca para ver mais.';
$string['participation_of'] = '{$a->n} de {$a->total}';
$string['participation_of_length'] = 'de {$a}';
$string['participation_open'] = 'Abrir';
$string['participation_participant'] = '{$a} participante';
$string['participation_participants'] = '{$a} participantes';
$string['participation_pending_few'] = 'Menos da metade acompanhou';
$string['participation_pending_unmatched'] = 'Com participantes não associados';
$string['participation_period_all'] = 'Todas';
$string['participation_period_last10'] = 'As últimas 10';
$string['participation_period_lastmonth'] = 'Mês passado';
$string['participation_period_month'] = 'Este mês';
$string['participation_period_weeks4'] = 'As últimas 4 semanas';
$string['participation_range'] = '{$a->first} a {$a->last} de {$a->total}';
$string['participation_reading_failed'] = 'Erro na leitura';
$string['participation_reading_nodata'] = 'Sem reunião no Google';
$string['participation_recording_started'] = 'Gravação iniciada';
$string['participation_recording_unseen'] = 'Gravação não assistida';
$string['participation_recording_visible'] = 'Visível para os estudantes';
$string['participation_recording_watched'] = 'Assistiu à gravação';
$string['participation_remove_filter'] = 'Remover este filtro';
$string['participation_search_class'] = 'Título ou data';
$string['participation_search_for'] = 'Busca: {$a}';
$string['participation_search_question'] = 'Buscar pelo texto';
$string['participation_search_student'] = 'Buscar pelo nome';
$string['participation_see_classes'] = 'Ver aulas';
$string['participation_state_before'] = 'Antes da inscrição';
$string['participation_state_live'] = 'Ao vivo';
$string['participation_state_none'] = 'Nenhum dos dois';
$string['participation_state_part'] = 'Em parte';
$string['participation_state_recording'] = 'Gravação';
$string['participation_state_unread'] = 'Presença não lida';
$string['participation_strftimeday'] = '%d/%m';
$string['participation_tab_classes'] = 'Aulas';
$string['participation_tab_questions'] = 'Questões';
$string['participation_tab_staff'] = 'Equipe';
$string['participation_tab_students'] = 'Alunos';
$string['participation_tile_came'] = 'Comparecimento médio';
$string['participation_tile_followed'] = 'das aulas com presença lida';
$string['participation_tile_live'] = 'de {$a} aulas lidas';
$string['participation_tile_live_one'] = 'de {$a} aula lida';
$string['participation_tile_missed'] = 'Perderam as {$a} últimas';
$string['participation_tile_recordings'] = 'de {$a} gravações visíveis';
$string['participation_tile_recordings_one'] = 'de {$a} gravação visível';
$string['participation_tile_recordings_title'] = 'Gravações assistidas';
$string['participation_tile_see'] = 'Ver quem são';
$string['participation_tile_unmatched'] = 'Participantes não associados';
$string['participation_tile_unread'] = 'Sem presença lida';
$string['participation_tile_unread_none'] = 'todas foram lidas';
$string['participation_tile_unread_some'] = 'aguardando, com erro ou sem reunião';
$string['participation_tile_watched'] = 'Viram cada gravação';
$string['participation_tile_watched_sub'] = 'dos alunos, em média';
$string['participation_title'] = 'Participação';
$string['participation_view'] = 'Visualização';
$string['participation_view_map'] = 'Mapa de aulas';
$string['participation_view_table'] = 'Tabela';
$string['participation_wrong'] = '{$a} erradas';
$string['participation_wrong_half'] = 'Metade ou mais';
$string['participation_wrong_none'] = 'Ninguém';
$string['participation_wrong_some'] = 'Menos da metade';
$string['play'] = 'Reproduzir';
$string['player_help_body'] = 'Faça login no Google ou permita cookies de terceiros para drive.google.com. Se a gravação for muito recente, ela pode ainda não ter sido compartilhada com você: tente novamente mais tarde ou abra-a no Drive.';
$string['pluginadministration'] = 'Administração do Google Meet™ para Moodle';
$string['pluginname'] = 'Google Meet™ para Moodle';
$string['practice_back_activity'] = 'Voltar às aulas';
$string['practice_back_landing'] = 'Voltar à prática';
$string['practice_back_to_summary'] = 'Voltar ao resumo';
$string['practice_check'] = 'Verificar';
$string['practice_correct'] = 'Correto';
$string['practice_correct_answer'] = 'Resposta correta:';
$string['practice_failed_button'] = 'Revisar minhas respostas erradas ({$a})';
$string['practice_failed_none'] = 'Nada para revisar: você não tem questões cuja última resposta tenha sido errada.';
$string['practice_failed_start'] = 'Iniciar revisão';
$string['practice_failed_text'] = 'Você tem {$a} questões cuja última resposta foi errada, em todas as aulas.';
$string['practice_failed_title'] = 'Revisar minhas respostas erradas';
$string['practice_finish'] = 'Finalizar';
$string['practice_incorrect'] = 'Incorreto';
$string['practice_live_score'] = 'Corretas: {$a}';
$string['practice_loading'] = 'Carregando questões...';
$string['practice_next'] = 'Próxima';
$string['practice_page_title'] = 'Prática';
$string['practice_progress'] = 'Questão {$a->current} de {$a->total}';
$string['practice_result_good'] = 'Bom trabalho. Revise as questões que errou e tente novamente.';
$string['practice_result_great'] = 'Excelente: você domina esta aula. Revise-a novamente em alguns dias para fixar o conteúdo.';
$string['practice_result_low'] = 'Volte ao resumo e aos pontos-chave desta aula e, depois, refaça as questões que errou.';
$string['practice_retry'] = 'Tentar novamente';
$string['practice_retry_all'] = 'Repetir todas';
$string['practice_review_wrong'] = 'Revisar questões erradas ({$a})';
$string['practice_right_option'] = 'Resposta correta';
$string['practice_round_review'] = 'Revisando questões erradas';
$string['practice_score'] = '{$a->correct} de {$a->total} corretas';
$string['practice_session_empty'] = 'Não há questões para esta prática no momento.';
$string['practice_session_from'] = 'Da aula: {$a}';
$string['practice_session_result_great'] = 'Excelente. Volte em alguns dias para consolidar o conteúdo.';
$string['practice_session_result_low'] = 'Volte às aulas de onde vêm estas questões e tente novamente.';
$string['practice_title'] = 'Questões de prática';
$string['practice_topic_button'] = 'Praticar por tópico';
$string['practice_topic_meta'] = 'Aulas: {$a->recordings} · Questões: {$a->questions}';
$string['practice_topic_none'] = 'Ainda não há tópicos com questões publicadas.';
$string['practice_topic_session_title'] = 'Tópico: {$a}';
$string['practice_topic_text'] = 'Questões de todas as aulas que abordam o tópico.';
$string['practice_topic_title'] = 'Praticar por tópico';
$string['practice_your_answer'] = 'Sua resposta';
$string['privacy:aireviews'] = 'Resumos de IA publicados';
$string['privacy:attendance'] = 'Presença';
$string['privacy:metadata:core_oauth2'] = 'A atividade Google Meet utiliza o subsistema OAuth 2 para autenticar os usuários nos serviços do Google.';
$string['privacy:metadata:google_calendar'] = 'Os eventos e a sala do Meet são criados e lidos no Google Agenda do usuário, em nome dele, com a autorização OAuth 2.';
$string['privacy:metadata:google_calendar:guest'] = 'Quando o organizador fecha a reunião para quem não participa da atividade, o endereço de e-mail de cada participante (a conta Google vinculada ou o e-mail do Moodle) é incluído como convidado do evento. O organizador o vê, e o evento aparece no Google Agenda do participante. Os outros participantes não o veem.';
$string['privacy:metadata:google_calendar:userid'] = 'A identidade do usuário autenticado é enviada ao Google Agenda para gerenciar os eventos e a sala do Meet dele.';
$string['privacy:metadata:google_drive'] = 'As gravações são lidas do Google Drive do usuário, em nome dele, com a autorização OAuth 2.';
$string['privacy:metadata:google_drive:linksharing'] = 'Quando o site compartilha as gravações por link, o Google Drive é instruído a deixar qualquer pessoa com o link da gravação assisti-la; as vozes, imagens e nomes que ela contém ficam abertos a quem receber esse link.';
$string['privacy:metadata:google_drive:query'] = 'O que o organizador digita para encontrar um vídeo dele e vinculá-lo como gravação.';
$string['privacy:metadata:google_drive:userid'] = 'A identidade do usuário autenticado é enviada ao Google Drive para acessar suas gravações.';
$string['privacy:metadata:google_gemini'] = 'As transcrições das gravações e, como alternativa, o vídeo completo da gravação são enviados à API do Google Gemini para gerar a análise. Podem conter dados pessoais como nomes e vozes dos participantes.';
$string['privacy:metadata:google_gemini:duration'] = 'A duração da gravação, enviada com a transcrição ou o vídeo.';
$string['privacy:metadata:google_gemini:title'] = 'O nome da gravação, enviado com a transcrição ou o vídeo. Pode conter o nome da turma ou de uma pessoa.';
$string['privacy:metadata:google_gemini:transcript'] = 'O texto da transcrição da gravação enviado para análise.';
$string['privacy:metadata:google_gemini:video'] = 'O arquivo de vídeo completo da gravação, enviado para análise quando não há transcrição disponível.';
$string['privacy:metadata:googlemeet'] = 'Informações sobre as instâncias da atividade Google Meet.';
$string['privacy:metadata:googlemeet:creatoremail'] = 'O endereço de e-mail da conta Google usada para criar a sala do Meet. É armazenado como propriedade da atividade; o usuário do Moodle dono dessa conta é registrado à parte (creatoruserid).';
$string['privacy:metadata:googlemeet:creatoruserid'] = 'O usuário do Moodle dono da conta Google do organizador; as tarefas em segundo plano agem como esse usuário.';
$string['privacy:metadata:googlemeet_account'] = 'As contas Google que as pessoas comprovaram ser delas, pelas quais a presença do Google Meet as reconhece.';
$string['privacy:metadata:googlemeet_account:email'] = 'O endereço de e-mail da conta, como o Google respondeu. Esvaziado quando a conta é removida.';
$string['privacy:metadata:googlemeet_account:googleid'] = 'O id da conta no Google. Quando uma conta com que a pessoa também fez login é removida, fica um código sem volta dele, para que o próximo login não a guarde de novo.';
$string['privacy:metadata:googlemeet_account:issuerid'] = 'O serviço do Google do site pelo qual a conta foi comprovada.';
$string['privacy:metadata:googlemeet_account:linkedloginid'] = 'O login vinculado de que a conta veio.';
$string['privacy:metadata:googlemeet_account:source'] = 'Se a pessoa conectou a conta ou entrou no Moodle com ela.';
$string['privacy:metadata:googlemeet_account:timecreated'] = 'Quando a conta foi guardada.';
$string['privacy:metadata:googlemeet_account:timemodified'] = 'Quando ela foi alterada pela última vez.';
$string['privacy:metadata:googlemeet_account:timeremoved'] = 'Quando ela foi removida.';
$string['privacy:metadata:googlemeet_account:userid'] = 'A pessoa dona da conta.';
$string['privacy:metadata:googlemeet_ai_analysis'] = 'Análise das gravações gerada por IA. A transcrição pode conter incidentalmente os nomes ou as falas das pessoas da aula. O conteúdo pertence a uma gravação; o único usuário do Moodle armazenado é o professor que o publicou para os alunos (reviewedby).';
$string['privacy:metadata:googlemeet_ai_analysis:chapters'] = 'Capítulos com marcação de tempo gerados por IA, extraídos da transcrição da gravação.';
$string['privacy:metadata:googlemeet_ai_analysis:error'] = 'O texto de erro de uma análise que falhou, que pode citar a transcrição ou a resposta do serviço de IA.';
$string['privacy:metadata:googlemeet_ai_analysis:keypoints'] = 'Pontos-chave extraídos do conteúdo da gravação gerados por IA.';
$string['privacy:metadata:googlemeet_ai_analysis:reviewedby'] = 'O professor que publicou o conteúdo de IA para os alunos.';
$string['privacy:metadata:googlemeet_ai_analysis:summary'] = 'Um resumo do conteúdo da gravação gerado por IA.';
$string['privacy:metadata:googlemeet_ai_analysis:timereviewed'] = 'Quando o conteúdo de IA foi publicado para os alunos.';
$string['privacy:metadata:googlemeet_ai_analysis:topics'] = 'Tópicos abordados no conteúdo da gravação gerados por IA.';
$string['privacy:metadata:googlemeet_ai_analysis:transcript'] = 'Uma transcrição da gravação, que pode conter os nomes ou as vozes dos participantes da aula.';
$string['privacy:metadata:googlemeet_attendance'] = 'Participantes de cada aula ao vivo, lidos do Google Meet. Um participante não associado a nenhum usuário do Moodle é mantido com o nome, o e-mail e o id do Google devolvidos pelo Google até que a atividade seja excluída, o curso seja reiniciado ou os dados da atividade sejam excluídos. Uma pessoa cuja presença foi apagada deixa uma linha vazia com um hash irreversível, para que uma nova leitura da aula não a grave outra vez.';
$string['privacy:metadata:googlemeet_attendance:displayname'] = 'O nome exibido no Google Meet.';
$string['privacy:metadata:googlemeet_attendance:durationseconds'] = 'Tempo total na aula.';
$string['privacy:metadata:googlemeet_attendance:email'] = 'O e-mail do participante, quando o Google o fornece.';
$string['privacy:metadata:googlemeet_attendance:eventid'] = 'A aula de que participou.';
$string['privacy:metadata:googlemeet_attendance:googleuserid'] = 'O id do Google do participante conectado.';
$string['privacy:metadata:googlemeet_attendance:isstaff'] = 'Se o usuário conduzia a aula (como professor, por exemplo) quando a presença foi lida.';
$string['privacy:metadata:googlemeet_attendance:matchedby'] = 'Como o participante foi associado ao usuário (e-mail, id do Google, nome ou por um professor).';
$string['privacy:metadata:googlemeet_attendance:participanttype'] = 'Se o participante estava conectado ao Google, anônimo ou entrou por telefone.';
$string['privacy:metadata:googlemeet_attendance:sessions'] = 'Quantas vezes o participante entrou.';
$string['privacy:metadata:googlemeet_attendance:spans'] = 'Cada vez que o participante entrou e saiu da aula.';
$string['privacy:metadata:googlemeet_attendance:timecreated'] = 'Quando a presença foi lida do Google.';
$string['privacy:metadata:googlemeet_attendance:timejoined'] = 'Quando o participante entrou pela primeira vez.';
$string['privacy:metadata:googlemeet_attendance:timeleft'] = 'Quando o participante saiu pela última vez.';
$string['privacy:metadata:googlemeet_attendance:timemodified'] = 'Quando a presença foi atualizada pela última vez.';
$string['privacy:metadata:googlemeet_attendance:userid'] = 'O usuário associado.';
$string['privacy:metadata:googlemeet_guestlists'] = 'Os organizadores dos eventos do Google Agenda em que o plugin mantém convidados.';
$string['privacy:metadata:googlemeet_guestlists:creatoremail'] = 'A conta Google do organizador.';
$string['privacy:metadata:googlemeet_guestlists:creatoruserid'] = 'O organizador do evento.';
$string['privacy:metadata:googlemeet_guests'] = 'As pessoas convidadas para a reunião de uma atividade, como convidadas do evento no Google Agenda.';
$string['privacy:metadata:googlemeet_guests:addresshash'] = 'Um código com chave que reconhece o endereço de e-mail convidado. O endereço em si não é guardado.';
$string['privacy:metadata:googlemeet_guests:timecreated'] = 'Quando a pessoa foi convidada.';
$string['privacy:metadata:googlemeet_guests:userid'] = 'A pessoa que foi convidada.';
$string['privacy:metadata:googlemeet_meetapi'] = 'A API REST do Google Meet é lida com a conta do organizador, para as gravações e, quando ligada, para a presença: o código da reunião e o intervalo de tempo das aulas são enviados ao Google. A presença traz os nomes e os ids do Google dos participantes.';
$string['privacy:metadata:googlemeet_meetapi:displayname'] = 'Nomes dos participantes e ids do Google retornados pelo Google Meet.';
$string['privacy:metadata:googlemeet_notify_done'] = 'Quais lembretes foram enviados a qual usuário. As linhas de uma aula são excluídas depois que ela começa.';
$string['privacy:metadata:googlemeet_notify_done:eventid'] = 'A aula a que o lembrete se refere';
$string['privacy:metadata:googlemeet_notify_done:kind'] = 'Qual lembrete foi enviado (minutos antes ou horas antes da aula)';
$string['privacy:metadata:googlemeet_notify_done:timesent'] = 'Quando o lembrete foi enviado';
$string['privacy:metadata:googlemeet_notify_done:userid'] = 'O usuário que o recebeu';
$string['privacy:metadata:googlemeet_practice_attempts'] = 'Respostas dadas por cada usuário nas questões de prática.';
$string['privacy:metadata:googlemeet_practice_attempts:correct'] = 'Se a resposta estava correta.';
$string['privacy:metadata:googlemeet_practice_attempts:googlemeetid'] = 'A atividade a que a resposta pertence.';
$string['privacy:metadata:googlemeet_practice_attempts:questionid'] = 'A questão respondida.';
$string['privacy:metadata:googlemeet_practice_attempts:recordingid'] = 'A gravação à qual a questão pertence.';
$string['privacy:metadata:googlemeet_practice_attempts:timecreated'] = 'Quando a resposta foi dada.';
$string['privacy:metadata:googlemeet_practice_attempts:userid'] = 'O usuário que respondeu.';
$string['privacy:metadata:googlemeet_recording_progress'] = 'Armazena o progresso de visualização de cada usuário nas gravações do Google Meet.';
$string['privacy:metadata:googlemeet_recording_progress:completed'] = 'Se esse tempo chegou ao ponto em que a gravação conta como assistida.';
$string['privacy:metadata:googlemeet_recording_progress:markedviewed'] = 'Se o usuário marcou a gravação como assistida manualmente; isso nunca conta para a conclusão da atividade.';
$string['privacy:metadata:googlemeet_recording_progress:recordingid'] = 'O ID da gravação.';
$string['privacy:metadata:googlemeet_recording_progress:timecreated'] = 'O momento em que o progresso de visualização foi criado pela primeira vez.';
$string['privacy:metadata:googlemeet_recording_progress:timemodified'] = 'O momento em que o progresso de visualização foi atualizado pela última vez.';
$string['privacy:metadata:googlemeet_recording_progress:userid'] = 'O ID do usuário.';
$string['privacy:metadata:googlemeet_recording_progress:watchedseconds'] = 'Segundos em que a página da gravação ficou aberta e visível.';
$string['privacy:metadata:googlemeet_recording_subs'] = 'Armazena os usuários inscritos para receber notificações quando novas gravações estão disponíveis em uma atividade Google Meet.';
$string['privacy:metadata:googlemeet_recording_subs:googlemeetid'] = 'O ID da atividade Google Meet.';
$string['privacy:metadata:googlemeet_recording_subs:timecreated'] = 'Quando o usuário assinou as notificações.';
$string['privacy:metadata:googlemeet_recording_subs:userid'] = 'O ID do usuário.';
$string['privacy:metadata:googlemeet_recordings'] = 'Informações sobre as gravações sincronizadas do Google Drive, incluindo a transcrição original do Meet e as anotações do Gemini. Ambas podem conter os nomes ou as falas das pessoas da aula. Os dados pertencem a uma gravação, não a um usuário do Moodle.';
$string['privacy:metadata:googlemeet_recordings:name'] = 'O nome do arquivo da gravação.';
$string['privacy:metadata:googlemeet_recordings:notesdocid'] = 'O identificador, no Google Drive, do documento de anotações da gravação.';
$string['privacy:metadata:googlemeet_recordings:notestext'] = 'As anotações da gravação geradas pelo Gemini, que podem conter os nomes ou as falas dos participantes da aula.';
$string['privacy:metadata:googlemeet_recordings:transcriptfileid'] = 'O identificador, no Google Drive, do arquivo de transcrição da gravação.';
$string['privacy:metadata:googlemeet_recordings:transcripttext'] = 'A transcrição original do Google Meet da gravação, que pode conter os nomes ou a fala dos participantes da aula.';
$string['privacy:metadata:googlemeet_recordings:webviewlink'] = 'O link do Google Drive usado para ver a gravação.';
$string['privacy:metadata:googlemeet_sync_log'] = 'Registro das sincronizações com o Google Drive e o Google Agenda, uma linha por execução, mantido por 60 dias. Não armazena id de usuário.';
$string['privacy:metadata:googlemeet_sync_log:message'] = 'O texto do resultado ou do erro da execução; pode citar a conta Google do organizador, cujo e-mail é armazenado mascarado.';
$string['privacy:metadata:googlemeet_sync_log:timequeued'] = 'Quando a execução foi solicitada.';
$string['privacy:metadata:preference:keypoints'] = 'O estado da lista de revisão dos pontos-chave de cada gravação (uma preferência por gravação): quais pontos-chave o usuário marcou como revisados.';
$string['privacy:metadata:preference:lastjump'] = 'O último capítulo ou marcação de tempo que o usuário abriu em cada gravação (uma preferência por gravação), usado para oferecer "Continuar em". Não é a posição real de reprodução.';
$string['privacy:metadata:preference:meetscope'] = 'Quando o usuário vinculou o Google com acesso aos dados de reuniões do Google Meet.';
$string['privacy:metadata:preference:participationcolumns'] = 'As colunas que você escolheu para cada tabela da página de participação.';
$string['privacy:metadata:preference:recordingsview'] = 'O layout das gravações que o usuário escolheu na página da atividade (cartões ou lista), comum a todas as atividades Google Meet.';
$string['privacy:metadata:preference:settingsscope'] = 'Quando o usuário vinculou o Google com a permissão de alterar as configurações das salas dele no Google Meet.';
$string['privacy:practiceattempts'] = 'Respostas de prática';
$string['process_autosync_task'] = 'Sincronizar automaticamente as gravações do Google Meet após o fim das aulas';
$string['process_recording_enrichment_task'] = 'Buscar as transcrições e as anotações das novas gravações do Google Meet';
$string['progress_count_started'] = '{$a} iniciadas';
$string['progress_count_started_one'] = '{$a} iniciada';
$string['progress_count_watched'] = '{$a} assistidas';
$string['progress_count_watched_one'] = '{$a} assistida';
$string['progress_summary_detail'] = '{$a->watched} · {$a->started} de {$a->total} aulas';
$string['progress_summary_watchedonly'] = '{$a->watched} de {$a->total} aulas';
$string['question_advanced_edit'] = 'Edição avançada no banco de questões';
$string['question_answer_correct'] = 'Correta';
$string['question_answer_option'] = 'Resposta {$a}';
$string['question_bulk_actions'] = 'Ações para as questões selecionadas';
$string['question_bulk_discard'] = 'Descartar selecionadas';
$string['question_bulk_discard_confirm'] = 'Descartar as questões em rascunho selecionadas?';
$string['question_bulk_publish_count'] = 'Publicar selecionadas ({$a})';
$string['question_category_name'] = 'Google Meet: {$a}';
$string['question_correct_answer'] = 'Resposta correta';
$string['question_deselect_all'] = 'Desmarcar todas';
$string['question_discard'] = 'Descartar';
$string['question_discard_confirm'] = 'Descartar esta questão em rascunho?';
$string['question_discard_ready_error'] = 'Somente questões em rascunho podem ser descartadas.';
$string['question_edit'] = 'Editar';
$string['question_empty_student'] = 'Ainda não há questões publicadas para esta aula.';
$string['question_empty_teacher'] = 'Gere questões com IA para criar rascunhos, que um professor revisa antes de publicar.';
$string['question_explanation'] = 'Explicação e referência';
$string['question_generate_ai'] = 'Gerar questões com IA';
$string['question_generate_failed'] = 'A última solicitação para gerar perguntas falhou. Você pode tentar de novo.';
$string['question_generate_more'] = 'Gerar mais';
$string['question_generate_task'] = 'Gerar questões de IA do Google Meet';
$string['question_generated'] = 'As questões foram geradas.';
$string['question_generating'] = 'Gerando questões...';
$string['question_no_reference'] = 'sem referência detectada';
$string['question_no_transcript_error'] = 'Não há transcrição disponível para gerar questões.';
$string['question_practice_stats'] = 'Prática: {$a->pct}% corretas ({$a->attempts} respostas de {$a->users} alunos)';
$string['question_publish'] = 'Publicar';
$string['question_publish_activity'] = 'Publicar todas as questões em rascunho da atividade';
$string['question_publish_activity_confirm'] = '{$a} questões em rascunho de todas as aulas desta atividade serão publicadas e os alunos as verão na prática. Cada aula é publicada por inteiro ou não é publicada: se uma de suas questões falhar na verificação automática, essa aula permanece em rascunho.';
$string['question_publish_activity_count'] = 'Publicar todos os rascunhos da atividade ({$a})';
$string['question_publish_activity_none'] = 'Não há questões em rascunho nesta atividade.';
$string['question_publish_activity_partial'] = '{$a} questões publicadas. Estas aulas permaneceram em rascunho:';
$string['question_publish_batch_failed'] = 'Nenhuma questão foi publicada: um lote é publicado por inteiro ou não é publicado. Corrija a questão abaixo e tente novamente.';
$string['question_publish_error'] = 'Não foi possível publicar as questões.';
$string['question_publish_recording'] = 'Publicar todas desta aula';
$string['question_publish_recording_confirm'] = 'As {$a} questões em rascunho desta aula serão publicadas e os alunos as verão na prática.';
$string['question_publish_recording_count'] = 'Publicar todas desta aula ({$a})';
$string['question_publish_recording_failed'] = '{$a} questões não publicadas em';
$string['question_published_count'] = '{$a} questões publicadas.';
$string['question_publishing'] = 'Publicando…';
$string['question_reference_label'] = 'Referência:';
$string['question_reload'] = 'Atualizar a página';
$string['question_select_all'] = 'Selecionar todas';
$string['question_status_draft'] = 'Rascunho';
$string['question_status_published'] = 'Publicada';
$string['question_stem'] = 'Enunciado';
$string['question_unpublish'] = 'Despublicar';
$string['question_unpublish_confirm'] = 'Cancelar a publicação desta questão? Os alunos deixarão de vê-la.';
$string['recordedspan_times'] = 'Gravado das {$a->start} às {$a->end}';
$string['recording'] = 'Gravação';
$string['recording_embed_unavailable'] = 'Esta gravação não pode ser reproduzida nesta página.';
$string['recording_embed_unavailable_help'] = 'Ela pode ainda não ter sido compartilhada ou não ser um arquivo de vídeo do Drive. Tente abri-la no Drive.';
$string['recording_hidden'] = 'Oculta para os alunos';
$string['recording_hide_from_students_button'] = 'Ocultar dos alunos';
$string['recording_mark_viewed'] = 'Marcar como assistida';
$string['recording_new'] = 'Nova';
$string['recording_play_aria'] = 'Abrir aula gravada';
$string['recording_progress_aria'] = 'Situação de visualização: {$a}';
$string['recording_progress_completed'] = 'Assistida';
$string['recording_progress_left'] = 'Faltam {$a} min para contar como assistida';
$string['recording_progress_left_one'] = 'Falta {$a} min para contar como assistida';
$string['recording_progress_meter'] = 'Tempo de visualização que conta para “Assistida”';
$string['recording_progress_partial'] = 'Iniciada';
$string['recording_progress_saving'] = 'Salvando...';
$string['recording_progress_unseen'] = 'Não assistida';
$string['recording_purge'] = 'Excluir permanentemente';
$string['recording_purge_confirm'] = 'Excluir esta gravação permanentemente? A análise de IA, o progresso de visualização, as respostas de prática e os materiais dela também serão removidos. O arquivo continua no Google Drive, e a sincronização não a trará de volta, nem aqui nem em outra atividade deste curso.';
$string['recording_rename'] = 'Renomear gravação';
$string['recording_renamed'] = 'Nome salvo.';
$string['recording_restore'] = 'Restaurar';
$string['recording_resume_note'] = 'Último ponto que você abriu pelo Moodle (não é a posição exata de reprodução).';
$string['recording_show_to_students_button'] = 'Mostrar aos alunos';
$string['recording_shown'] = 'Visível para os alunos';
$string['recording_trash'] = 'Excluir';
$string['recording_trash_aria'] = 'Mover gravação para a lixeira';
$string['recording_trash_confirm'] = 'Esta gravação será movida para a lixeira. A sincronização não a trará de volta, nem aqui nem em outra atividade deste curso; você pode restaurá-la depois.';
$string['recording_view_summary'] = 'Ver resumo';
$string['recording_watch_cta'] = 'Abrir aula';
$string['recordingavailable_subject_many'] = '{$a->count} novas gravações disponíveis em {$a->name}';
$string['recordingavailable_subject_one'] = 'Nova gravação disponível em {$a->name}';
$string['recordingextras'] = 'Outros vídeos desta reunião';
$string['recordingextras_help'] = 'Gravações feitas fora do horário agendado ou com menos de {$a} minutos. Ficam ocultas para os alunos até você exibi-las e nunca contam como aulas.';
$string['recordingfilter'] = 'Filtro de nome da gravação';
$string['recordingfilter_help'] = 'Texto adicional a procurar nos nomes dos arquivos do Google Drive do organizador. A sincronização já encontra as gravações pelo registro de reuniões da sala, pelo código dela e pelo nome da atividade; o filtro **acrescenta** os arquivos cujo nome contém este texto e nunca deixa nenhum de fora.

**Quando usar**

* As gravações têm outro nome, por exemplo o título de um evento antigo no Google Agenda: digite a parte comum a todas.
* As gravações já aparecem na atividade: deixe vazio.

**Exemplo**: a atividade se chama "Biologia" e os arquivos, "Aula da unidade 3 - 2026/10/20": digite "Aula da unidade 3".

Escolha um texto que só as gravações desta aula tenham, porque uma palavra comum traz outros vídeos da mesma conta. Somente o organizador ou um administrador do site pode alterar o filtro.';
$string['recordingfilter_placeholder'] = 'por exemplo, Aula da unidade 3';
$string['recordingmakeextra'] = 'Mover para outros vídeos';
$string['recordingmakemain'] = 'Exibir como gravação da aula';
$string['recordingnotfound'] = 'Esta gravação não está mais disponível ou foi excluída.';
$string['recordingnotice_button_many'] = 'Assistir às gravações';
$string['recordingnotice_button_one'] = 'Assistir à gravação';
$string['recordingnotice_chapters'] = 'Capítulos';
$string['recordingnotice_closing'] = 'Hora de revisar! Rever as aulas é uma das melhores formas de consolidar o que você aprendeu.';
$string['recordingnotice_greeting'] = 'Olá, {$a},';
$string['recordingnotice_greeting_noname'] = 'Olá,';
$string['recordingnotice_intro_many'] = '{$a->count} novas gravações já estão disponíveis em "{$a->name}".';
$string['recordingnotice_intro_one'] = 'Uma nova gravação já está disponível em "{$a}".';
$string['recordingnotice_title_many'] = '{$a} novas gravações disponíveis';
$string['recordingnotice_title_one'] = 'Nova gravação disponível';
$string['recordingnotificationsubscription'] = 'Assinatura de notificações de gravações';
$string['recordingprogress'] = 'Progresso de visualização das gravações';
$string['recordingrunspastend'] = 'A gravação continuou {$a} min após o fim agendado';
$string['recordings'] = 'Gravações';
$string['recordings_filter_all'] = 'Todas';
$string['recordings_filter_all_topics'] = 'Todos os tópicos';
$string['recordings_filter_clear'] = 'Limpar filtros';
$string['recordings_filter_pending'] = 'Não assistidas ({$a})';
$string['recordings_filters'] = 'Filtros';
$string['recordings_filters_active'] = 'Filtros ativos: {$a}';
$string['recordings_no_filter_results'] = 'Nenhuma aula corresponde aos filtros.';
$string['recordings_no_query_results'] = 'Nenhuma aula corresponde a "{$a}".';
$string['recordings_page_next'] = 'Próxima';
$string['recordings_page_previous'] = 'Anterior';
$string['recordings_pagination_aria'] = 'Paginação das aulas';
$string['recordings_pagination_info'] = 'Mostrando {$a->start} a {$a->end} de {$a->total} aulas';
$string['recordings_pending_filter_aria'] = 'Filtrar por situação de visualização';
$string['recordings_pending_none'] = 'Você assistiu a todas as aulas. Parabéns!';
$string['recordings_query_results'] = 'Aulas contendo "{$a->query}": {$a->total} (no título, resumo, tópicos, anotações ou transcrição)';
$string['recordings_query_results_student'] = 'Aulas contendo "{$a->query}": {$a->total} (no título, resumo ou tópicos)';
$string['recordings_search_button'] = 'Pesquisar';
$string['recordings_search_label'] = 'Pesquisar aulas';
$string['recordings_search_placeholder'] = 'Pesquisar aulas gravadas…';
$string['recordings_search_placeholder_student'] = 'Pesquisar aulas gravadas…';
$string['recordings_sort_by'] = 'Ordenar por';
$string['recordings_topics_overflow_aria'] = 'mais {$a} tópicos';
$string['recordings_trash_count'] = 'Lixeira ({$a})';
$string['recordings_trash_created_at'] = 'Gravada em';
$string['recordings_trash_deleted_at'] = 'Excluída em';
$string['recordings_trash_purgeon'] = 'Será excluída em {$a}';
$string['recordings_trash_purgesoon'] = 'Será excluída em breve';
$string['recordings_view_cards'] = 'Cartões';
$string['recordings_view_label'] = 'Visualização';
$string['recordings_view_list'] = 'Lista';
$string['recordingsorder'] = 'Ordem das gravações';
$string['recordingsorder_asc'] = 'Mais antigas primeiro';
$string['recordingsorder_asc_short'] = 'Antigas';
$string['recordingsorder_desc'] = 'Mais recentes primeiro';
$string['recordingsorder_desc_short'] = 'Recentes';
$string['recordingsorder_help'] = 'A ordem em que a lista de gravações é aberta. Cada pessoa pode trocá-la na página durante a própria visita.

* **Mais recentes primeiro**: a última aula gravada aparece no topo.
* **Mais antigas primeiro**: a primeira aula do curso aparece no topo.

**Quando usar cada uma**

* Os alunos voltam toda semana para rever a aula que acabaram de ter: mais recentes primeiro.
* As gravações formam um curso a seguir desde o início: mais antigas primeiro.';
$string['recordingsource_drivesearch'] = 'Busca no Drive pelo nome';
$string['recordingsource_meetapi'] = 'Registro da reunião no Google Meet';
$string['recordingsources'] = 'Onde procurar as gravações';
$string['recordingsources_desc'] = 'Onde a sincronização procura as gravações. Com as duas opções marcadas, ela usa primeiro o registro da reunião e acrescenta o que só a busca pelo nome encontra.

* **Registro da reunião no Google Meet**: pergunta ao Google quais gravações cada reunião da sala teve. Encontra gravações com qualquer nome de arquivo e informa a qual aula cada uma pertence.
* **Busca no Drive pelo nome**: procura no Google Drive do organizador os vídeos cujo nome contém o código da reunião, o nome da atividade ou o "Filtro de nome da gravação".

**Quando usar cada uma**

* A maioria dos sites: as duas.
* O Google não aprovou a permissão do Meet para o seu cliente OAuth: só a busca pelo nome.
* Os organizadores guardam outros vídeos com nomes parecidos no mesmo Google Drive: só o registro da reunião.

O registro da reunião exige uma permissão a mais, meetings.space.readonly, que o Google classifica como sensível. Os professores que vincularam a conta antes de ela ser solicitada são convidados a vincular de novo; até lá, só a busca pelo nome funciona para eles.';
$string['recordingssettings'] = 'Exibição das gravações';
$string['recordingswiththename'] = 'Nome das gravações procuradas:';
$string['recordingsync'] = 'Sincronização das gravações';
$string['recurrenceeventdate'] = 'Série de aulas';
$string['recurrenceeventdate_help'] = 'Cria uma série de aulas, todas com o mesmo horário de início e de término, da "Data da aula" até "Repetir até".

* **Repetir em**: os dias da semana com aula. A "Data da aula" é sempre a primeira aula, mesmo que o dia dela não esteja selecionado.
* **Repetir a cada**: a quantidade de semanas entre uma semana com aulas e a seguinte.
* **Repetir até**: o último dia que pode ter aula, no máximo um ano depois da primeira.

**Quando usar**

* A turma se reúne toda semana: selecione os dias e repita a cada 1 semana.
* A turma se reúne em semanas alternadas: repita a cada 2 semanas.
* Uma única aula: deixe a série desligada.

**Exemplo**: primeira aula na segunda-feira, 2 de março, repetida às segundas e quartas a cada 1 semana até 25 de março, gera oito aulas.

Os horários seguem o fuso horário da atividade: um professor em outro fuso pode editá-la sem mudar o horário das aulas.';
$string['reminder_subject_hours'] = 'Próxima aula ao vivo: {$a->name} - {$a->date} {$a->start}-{$a->end} ({$a->timezone})';
$string['reminder_subject_minutes'] = 'Começa em breve: {$a->name} - {$a->date} {$a->start}-{$a->end} ({$a->timezone})';
$string['removecancelleddate'] = 'Remover';
$string['removeholidayperiod'] = 'Remover';
$string['repeatasfollows'] = 'Repetir a aula da seguinte forma';
$string['repeatevery'] = 'Repetir a cada';
$string['repeaton'] = 'Repetir em';
$string['repeatuntil'] = 'Repetir até';
$string['report_cell_marked'] = 'Marcada como assistida pelo aluno';
$string['report_download'] = 'Baixar o relatório';
$string['report_question_deleted'] = '(questão excluída)';
$string['requireaireview'] = 'Revisar o conteúdo de IA e as anotações do Gemini antes que os alunos os vejam';
$string['requireaireview_desc'] = 'Mantém oculto dos alunos o que uma IA escreveu até que um professor confira.

* **Ligada**: uma análise de IA nova ou gerada novamente (resumo, pontos-chave, tópicos e capítulos) espera até que um professor a publique ou salve uma edição dela. As "Anotações do Gemini" que o Google Meet escreveu esperam até que um professor as libere.
* **Desligada**: os alunos veem as duas assim que ficam prontas.

**Quando usar cada uma**

* As anotações e os resumos podem citar as pessoas da aula ou repetir o que elas disseram: ligada, o valor recomendado.
* Aulas sem participação dos alunos, como palestras gravadas: desligada pode bastar.

As questões de prática sempre começam como rascunho, seja qual for a escolha aqui.';
$string['reset_userdata'] = 'Excluir progresso de visualização, respostas de prática, assinaturas e presença';
$string['reset_userdata_help'] = 'Exclui o que as pessoas do curso fizeram em todas as atividades do Google Meet:

* o progresso de visualização, o "Continuar em" e as marcações nos pontos-chave;
* as respostas de prática;
* as assinaturas de novas gravações e o registro de lembretes enviados;
* a presença lida do Google Meet.

As gravações, os resumos de IA e as questões de prática permanecem.

**Exemplo**: uma nova turma começa no mesmo curso e vai usar as gravações do ano passado.';
$string['room_create'] = 'Criar a sala';
$string['room_create_account'] = 'A sala e o evento no Google Agenda são criados na conta {$a}, que passa a ser a organizadora.';
$string['room_create_again'] = 'Tentar novamente';
$string['room_create_busy'] = 'Outra pessoa estava criando a sala no mesmo momento. Se ela ainda não estiver aqui, tente novamente.';
$string['room_create_colleague'] = 'Para que um colega organize a aula, peça que ele abra esta atividade e crie a sala.';
$string['room_create_copy'] = 'Os alunos vão entrar pela nova sala. As gravações já listadas permanecem, e o link usado até agora continua funcionando para a outra atividade.';
$string['room_create_denied'] = 'O Google não permite que esta conta crie a sala. Pergunte ao administrador do seu Google Workspace se a conta pode usar o Google Agenda e o Google Meet.';
$string['room_create_disabled'] = 'Este site não cria salas do Google Meet. Informe o link de uma sala nas configurações da atividade.';
$string['room_create_failed'] = 'O Google não criou a sala. Tente novamente em instantes.';
$string['room_create_filter'] = 'O filtro de gravações da atividade será esvaziado. Se precisar dele, escreva-o de novo nas configurações, já como organizador.';
$string['room_create_login'] = 'O Google pede que você faça login novamente e permita o acesso ao Google Agenda.';
$string['room_create_login_first'] = 'Faça login na sua conta Google para criar a sala. Essa conta passa a ser a organizadora.';
$string['room_create_noclass'] = 'Todas as aulas desta atividade já passaram ou foram canceladas. Quem edita a atividade precisa adicionar uma data de aula nas configurações dela antes de a sala ser criada.';
$string['room_create_notyours'] = 'Só o organizador da atividade ou um administrador do site pode criá-la.';
$string['room_create_own'] = 'Criar uma sala para esta atividade';
$string['room_create_rules'] = 'A sala começa com estas regras da reunião, que o organizador pode mudar depois:';
$string['room_create_setup'] = 'O serviço do Google deste site não está pronto para criar salas. Avise o administrador do site que a API do Google Agenda precisa ser ativada.';
$string['room_created'] = 'A sala está pronta, e você é o organizador.';
$string['room_created_syncoff'] = 'A sincronização automática está desligada nesta atividade, e as gravações só chegam quando você usa "Sincronizar com o Google Drive". Para que cheguem sozinhas, quem edita a atividade preenche "Horas após o fim da aula para sincronizar" nas configurações dela.';
$string['room_enter_live'] = 'AO VIVO · Entrar na aula';
$string['room_enter_soon'] = 'Entrar na aula ao vivo';
$string['room_enter_teacher'] = 'Preparar a aula ao vivo · Entrar';
$string['room_next_class'] = 'Próxima aula: {$a}';
$string['room_none'] = 'Esta atividade ainda não tem sala do Google Meet. Os alunos não conseguem entrar na aula.';
$string['room_notice'] = 'Sala do Google Meet';
$string['room_notready'] = 'A sala desta aula ainda não está pronta.';
$string['room_settings'] = 'Editar as configurações da atividade';
$string['room_shared'] = 'Outra atividade usa a mesma sala do Google Meet, e esta não tem evento próprio no Google Agenda. Se cada uma deve ter a sua sala, crie uma para esta atividade.';
$string['room_teacher_note'] = 'Disponível para a equipe docente preparar a aula ao vivo.';
$string['roomcreator'] = 'Organizador:';
$string['roomlater'] = 'Criar a sala depois';
$string['roomlater_help'] = 'Salva a atividade sem uma sala do Google Meet. Enquanto a sala não é criada, os alunos veem as datas, mas não conseguem entrar.

**Quando usar**

- Para preparar a atividade para um colega: quem cria a sala na página da atividade passa a ser o organizador, com a própria conta Google.
- Quando o Google não responde e a atividade precisa ficar pronta agora.

**Exemplo**: em maio, você adiciona a aula de julho e deixa a sala para depois. O professor daquele mês abre a atividade, clica em "Criar a sala" e é o organizador.';
$string['roomname'] = 'Nome da sala';
$string['roomsettings'] = 'Configurações da sala';
$string['roomsettings_denied'] = 'Só o organizador da sala pode abrir as configurações dela, depois que a sala existe.';
$string['roomunavailable'] = 'A sala da aula ao vivo não está disponível. Peça ao seu professor que verifique o link da sala.';
$string['roomurl'] = 'URL da sala';
$string['roomurl_caution'] = 'Se a URL da sala mudar, as próximas sincronizações procuram as gravações da nova sala, e as já listadas permanecem. Se o organizador mudar, as próximas sincronizações procuram no Google Drive do novo; as gravações já listadas permanecem, e a que depois for apagada no outro Google Drive precisa ser removida aqui à mão.';
$string['roomurl_desc'] = 'A sala é criada e a URL dela é preenchida quando você salva.';
$string['schedule_next_badge'] = 'Próxima';
$string['schedule_sync_note'] = 'Cronograma definido pela equipe docente.';
$string['schedule_title'] = 'Cronograma das aulas';
$string['scheduletimezone'] = 'As datas e os horários desta atividade estão no fuso horário dela, {$a->schedule}. O seu fuso horário é {$a->yours}.';
$string['search_match_notes'] = 'Encontrado nas anotações';
$string['search_match_summary'] = 'Encontrado no resumo';
$string['search_match_topics'] = 'Encontrado nos tópicos';
$string['search_match_transcript'] = 'Encontrado na transcrição';
$string['servicenotenabled'] = 'O Google recusou a solicitação. Verifique se a Google Calendar API, a Google Drive API e a Google Meet API estão ativadas no projeto do Google Cloud.';
$string['sessionexpired'] = 'A sua sessão do Google expirou antes de a atividade ser salva. Faça login novamente.';
$string['sessionwindow_invalid'] = 'Informe minutos inteiros de 0 a {$a}, ou deixe vazio para usar o valor do site.';
$string['sessionwindowafter'] = 'Janela da aula: minutos após o término';
$string['sessionwindowafter_activity'] = 'Janela da aula: minutos após o término';
$string['sessionwindowafter_activity_help'] = 'Quantos minutos depois do fim agendado de uma aula uma gravação pode começar e ainda pertencer a ela.

* **Vazio**: o valor do site, hoje {$a} minutos, mostrado em cinza no campo.
* **0 a 720**: uma margem só para esta atividade.

**Quando usar cada uma**

* O valor do site serve para a maioria das atividades: deixe vazio.
* As aulas costumam começar atrasadas ou são retomadas depois de um intervalo longo: um número maior.
* A mesma sala é usada para outra coisa logo depois da aula: um número menor.

**Exemplo**: com 180, uma gravação iniciada às 21h30 ainda pertence a uma aula agendada até as 20h.';
$string['sessionwindowafter_desc'] = 'Quantos minutos depois do fim agendado de uma aula uma gravação pode começar e ainda pertencer a ela, de 0 a 720. Cada atividade pode definir a própria margem.

**Exemplo**: com 180, uma gravação iniciada às 21h30 ainda pertence a uma aula agendada até as 20h.';
$string['sessionwindowbefore'] = 'Janela da aula: minutos antes do início';
$string['sessionwindowbefore_activity'] = 'Janela da aula: minutos antes do início';
$string['sessionwindowbefore_activity_help'] = 'Quantos minutos antes de uma aula agendada uma gravação do Google Meet pode começar e ainda pertencer a ela.

* **Vazio**: o valor do site, hoje {$a} minutos, mostrado em cinza no campo.
* **0 a 720**: uma margem só para esta atividade.

**Quando usar cada uma**

* O valor do site serve para a maioria das atividades: deixe vazio.
* O professor abre a sala e começa a gravar muito antes da aula: um número maior.

**Exemplo**: com 60, uma gravação iniciada às 18h10 pertence à aula das 19h, e uma iniciada às 17h50 não. Quando duas aulas poderiam ficar com a mesma gravação, ela vai para a que começa mais perto.';
$string['sessionwindowbefore_desc'] = 'Quantos minutos antes de uma aula agendada uma gravação do Google Meet pode começar e ainda pertencer a ela, de 0 a 720. Cada atividade pode definir a própria margem.

**Exemplo**: com 60, uma gravação iniciada às 18h10 pertence à aula das 19h, e uma iniciada às 17h50 não.

Quando duas aulas poderiam ficar com a mesma gravação, ela vai para a que começa mais perto.';
$string['show'] = 'Mostrar';
$string['stalerecurrence_body'] = 'A atividade "{$a->activity}" no curso "{$a->course}" ainda tem {$a->futurecount} aula(s) futura(s) agendada(s), mas sua última gravação foi em {$a->lastrecording}. Se as aulas ao vivo terminaram, encerre a série definindo "Repetir até" para uma data passada aqui: {$a->editurl}';
$string['stalerecurrence_body_html'] = 'A atividade "<strong>{$a->activity}</strong>" no curso "<strong>{$a->course}</strong>" ainda tem <strong>{$a->futurecount}</strong> aula(s) futura(s) agendada(s), mas sua última gravação foi em <strong>{$a->lastrecording}</strong>.<br>Se as aulas ao vivo terminaram, encerre a série definindo <em>Repetir até</em> para uma data passada: <a href="{$a->editurl}">edite a atividade</a>.';
$string['stalerecurrence_editlink'] = 'Editar a atividade';
$string['stalerecurrence_enabled'] = 'Avisar sobre séries abandonadas';
$string['stalerecurrence_enabled_desc'] = 'Verifica toda semana e envia aos administradores do site uma mensagem para cada atividade encontrada. Só são verificadas as atividades que já tiveram alguma gravação, de modo que uma que nunca é gravada não gera aviso.';
$string['stalerecurrence_heading'] = 'Avisos de séries abandonadas';
$string['stalerecurrence_heading_desc'] = 'Avisa os administradores do site sobre atividades que ainda têm aulas agendadas, mas deixaram de ter gravações, sinal de que as aulas terminaram e ninguém encerrou a série.';
$string['stalerecurrence_renotifydays'] = 'Notificar novamente após (dias)';
$string['stalerecurrence_renotifydays_desc'] = 'Quantos dias se passam até uma nova mensagem aos administradores sobre uma atividade que continua na mesma situação. Uma nova gravação encerra o aviso.

**Exemplo**: com 28, uma série que ninguém encerrou é informada cerca de uma vez por mês.';
$string['stalerecurrence_subject'] = 'Uma série de aulas do Google Meet parece abandonada: {$a->activity}';
$string['stalerecurrence_task'] = 'Verificar séries de aulas abandonadas do Google Meet';
$string['stalerecurrence_weeks'] = 'Semanas sem gravação';
$string['stalerecurrence_weeks_desc'] = 'Quantas semanas podem passar sem uma nova gravação, com aulas ainda agendadas, antes que a atividade seja informada.

**Exemplo**: com 3, uma aula semanal gravada pela última vez em 1º de março é informada na primeira verificação depois de 22 de março. Use um número maior que o seu recesso mais longo.';
$string['strftimedmy'] = '%a. %d %b. %Y';
$string['strftimedmyhm'] = '%a. %d %b. %Y %H:%M';
$string['strftimehm'] = '%H:%M';
$string['subscriberecordings'] = 'Receber avisos';
$string['subtitlelanguage'] = 'Idioma das legendas';
$string['subtitlelanguage_desc'] = 'O idioma das legendas automáticas a buscar no Google Drive quando uma gravação não tem transcrição do Google Meet. Use o código que o Google usa para o idioma falado nas aulas. Se o campo estiver vazio, es é usado.

**Exemplo**: en para inglês, es para espanhol, pt-BR para português do Brasil.

Só tem efeito quando o yt-dlp está instalado.';
$string['sync_already_running'] = 'Sincronização já em andamento. Tente novamente em alguns minutos.';
$string['sync_enrichment_queued'] = 'Transcrições, anotações e permissões estão sendo processadas em segundo plano.';
$string['sync_help_title'] = 'Como funciona a sincronização';
$string['sync_info'] = '<p>O Google precisa de um tempo depois da aula para salvar a gravação no Google Drive do organizador: pelo menos 10 minutos, e horas quando ela é longa. Uma gravação que ainda não chegou aparece em uma sincronização posterior.</p>
<p>O que a sincronização faz com uma gravação que já está aqui:</p>
<ul>
    <li>Você a moveu para a lixeira ou a excluiu: ela não volta.</li>
    <li>O arquivo dela foi excluído no Google Drive: ela vai para a lixeira aqui e volta se o arquivo for restaurado lá.</li>
</ul>
<p>Se uma gravação está no Google Drive do organizador e a sincronização não a encontra, o organizador que edita as gravações pode usar "Vincular gravação do Drive".</p>
<p>Se a aula não foi gravada, confira o espaço livre no Google Drive do organizador e no da organização, e veja <a href="https://support.google.com/meet/answer/9308681" target="_blank" rel="noopener">como gravar uma reunião na ajuda do Google.</a></p>';
$string['sync_new_recordings'] = '{$a} nova(s) gravação(ões) adicionada(s)';
$string['sync_no_changes'] = 'Sincronização concluída. {$a} gravação(ões) já estavam atualizadas';
$string['sync_no_recordings_found'] = 'Sincronização concluída. Nenhuma gravação encontrada no Google Drive para esta reunião';
$string['sync_notloggedin'] = 'Faça login na sua conta Google para sincronizar as gravações do Google Meet com o Moodle';
$string['sync_recordings_pending'] = 'O Google ainda está preparando a gravação de {$a} aula(s). Sincronize de novo em alguns minutos.';
$string['sync_reload'] = 'Recarregue para ver as alterações';
$string['sync_restored_recordings'] = '{$a} gravação(ões) restaurada(s) da lixeira';
$string['sync_settings'] = 'Configurações de sincronização';
$string['sync_status_failed'] = 'A sincronização com o Google Drive falhou. Tente novamente; se continuar falhando, peça a um administrador do site que verifique a conexão com o Google.';
$string['sync_status_notlinked'] = 'Sua conta Google não está vinculada (ou seu acesso expirou). Vincule-a novamente e tente de novo.';
$string['sync_status_nouser'] = 'O usuário que solicitou a sincronização não existe mais.';
$string['sync_status_queued'] = 'Sincronização na fila. Ela começará em segundo plano em instantes; você pode continuar trabalhando.';
$string['sync_status_requesting'] = 'Solicitando a sincronização…';
$string['sync_status_running'] = 'Sincronizando com o Google Drive…';
$string['sync_status_stale'] = 'A sincronização anterior não terminou (a tarefa em segundo plano não foi executada). Você pode solicitá-la novamente.';
$string['sync_trashed_recordings'] = '{$a} gravação(ões) movida(s) para a lixeira';
$string['sync_updated_recordings'] = '{$a} gravação(ões) atualizada(s)';
$string['syncproblem_gone'] = 'A conta do organizador no Moodle não existe, está suspensa ou não se distingue de outra com o mesmo e-mail. Um administrador, ou um professor que assuma com a própria conta Google, pode mudar o e-mail do organizador nas configurações da atividade.';
$string['syncproblem_group'] = 'O organizador não está no grupo desta atividade. Coloque-o no grupo ou mude o e-mail do organizador nas configurações da atividade.';
$string['syncproblem_left'] = 'O organizador não está mais ativo no curso. Inscreva-o novamente ou mude o e-mail do organizador nas configurações da atividade.';
$string['syncproblem_nocapability'] = 'O organizador não tem permissão para sincronizar gravações nesta atividade. Verifique o papel dele no curso.';
$string['syncproblem_noorganiser'] = 'A atividade não tem organizador. Crie a sala na página da atividade ou informe o e-mail do organizador nas configurações da atividade.';
$string['syncproblem_notlinked'] = 'A conta Google do organizador não está vinculada ao Moodle ou o vínculo expirou. O organizador precisa abrir a atividade e entrar na conta Google.';
$string['syncproblem_otheraccount'] = 'O organizador vinculou uma conta Google que não é a desta atividade. Ele precisa abrir a atividade e entrar no Google com o e-mail do organizador.';
$string['syncproblem_outage'] = 'O Google não respondeu durante vários dias.';
$string['syncretryinterval'] = 'Intervalo entre novas tentativas (segundos)';
$string['syncretryinterval_desc'] = 'Quantos segundos o Moodle espera entre duas tentativas de encontrar a gravação da mesma aula. No mínimo 60; quando não é possível acessar o Google, a espera nunca é menor que 6 horas.

**Exemplo**: 10800 são três horas. Um intervalo menor só ajuda quando as gravações costumam aparecer logo depois da aula.';
$string['syncwithgoogledrive'] = 'Sincronizar com o Google Drive';
$string['task_apply_meeting_rules'] = 'Aplicar as regras da reunião de uma atividade à sala do Google Meet';
$string['task_calendar_delete_event'] = 'Excluir o evento do Google Agenda de uma atividade do Google Meet excluída';
$string['task_calendar_update_event'] = 'Atualizar o evento do Google Agenda de uma atividade do Google Meet editada';
$string['task_forget_attendance_passes'] = 'Excluir da presença as entradas e saídas antigas';
$string['task_purge_trash'] = 'Limpar da lixeira as gravações expiradas';
$string['task_recognise_account'] = 'Procurar uma pessoa nas aulas já lidas';
$string['task_sync_guest_list'] = 'Atualizar os convidados de uma reunião';
$string['task_sync_guest_lists'] = 'Manter em dia os convidados das reuniões';
$string['task_sync_recordings'] = 'Sincronizar as gravações do Google Meet solicitadas por um professor';
$string['task_update_recording_sharing'] = 'Compartilhar ou deixar de compartilhar gravações no Google Drive';
$string['thereisnorecordingtoshow'] = 'Ainda não há aulas gravadas.';
$string['timeahead'] = 'Uma série de aulas não pode passar de um ano. Ajuste a primeira e a última data.';
$string['timedate'] = '%d/%m/%Y %H:%M';
$string['timestamp_seek_aria'] = 'Ir para {$a} no vídeo';
$string['to'] = 'às';
$string['today'] = 'Hoje';
$string['transcript_search_count'] = '{$a} resultados';
$string['transcript_search_label'] = 'Pesquisar na transcrição';
$string['transcript_search_match_aria'] = 'Resultado: ir para {$a} no vídeo';
$string['transcript_search_none'] = 'Nenhum resultado';
$string['transcript_search_placeholder'] = 'Pesquisar na transcrição… (Enter: próximo resultado)';
$string['trash_purge_dateformat'] = '%d/%m';
$string['trashretentiondays'] = 'Retenção da lixeira (dias)';
$string['trashretentiondays_desc'] = 'Quantos dias uma gravação que uma pessoa moveu para a lixeira fica lá antes de ser excluída definitivamente.

* **0**: nunca é excluída automaticamente.
* **1 ou mais**: depois desse prazo, também são excluídos a análise de IA, o progresso de visualização, as respostas de prática, os materiais e as questões de prática dela. As questões usadas em outro lugar, como em um questionário, são ocultadas.

**Exemplo**: com 30, uma gravação movida para a lixeira em 1º de março pode ser restaurada até 31 de março.

O arquivo continua no Google Drive, e a sincronização não traz a gravação de volta. As gravações que a própria sincronização moveu para a lixeira, porque o arquivo sumiu do Google Drive, nunca são excluídas automaticamente.';
$string['unlinkrecording'] = 'Desvincular gravação';
$string['unlinkrecording_confirm'] = 'Desvincular esta gravação da atividade? A análise de IA, o progresso de visualização, as respostas de prática e os materiais dela também serão removidos. O arquivo continua no Google Drive, e a sincronização não o traz de volta para esta atividade; o organizador pode vinculá-lo de novo.';
$string['unsubscriberecordings'] = 'Parar avisos';
$string['upcomingevents'] = 'Próximas aulas';
$string['url'] = 'URL da sala';
$string['url_failed'] = 'Informe uma URL válida do Google Meet';
$string['url_help'] = 'O endereço do Google Meet onde a aula acontece.

* Em uma atividade nova, com a sua conta Google conectada, o Moodle cria a sala e preenche o endereço ao salvar.
* Sem uma conta conectada, cole o endereço de uma sala criada por você no Google Meet.
* Em uma atividade existente, somente o organizador ou um administrador do site pode alterá-lo. As próximas sincronizações passam a procurar as gravações da nova sala, e as gravações já listadas permanecem.

**Exemplo**: https://meet.google.com/aaa-aaaa-aaa';
$string['visible'] = 'Visível';
$string['week'] = 'semana(s)';
$string['ytdlppath'] = 'Caminho do yt-dlp';
$string['ytdlppath_desc'] = 'O caminho completo do yt-dlp, um programa opcional que busca no Google Drive as legendas automáticas de uma gravação quando o Google Meet não deixou transcrição.

* **Vazio**: o Moodle o procura no PATH do servidor.
* **Um caminho**: esse programa é usado, se puder ser executado; caso contrário, o PATH é consultado.

**Exemplo**: /usr/local/bin/yt-dlp

Só administradores devem poder gravar nesse arquivo, porque o Moodle o executa: nunca use /tmp. Sem o yt-dlp, uma gravação sem transcrição só é analisada quando um professor cola uma ou usa "Transcrever a partir do vídeo".';
